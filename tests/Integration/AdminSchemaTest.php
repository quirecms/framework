<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\DBAL\Connection;
use Quire\Audit\AuditLog;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Database\MigrationsFactory;
use Quire\Extend\SchemaKinds;
use Quire\Extension\Boot\CompileTimeState;
use Quire\Extension\Boot\OfflineBoot;
use Quire\Extension\ExtensionManager;
use Quire\Extension\InstalledExtensions;
use Quire\Extension\Rebuild\AppRebuilderInterface;
use Quire\Extension\Rebuild\RebuildFailedException;
use Quire\Extension\State\ExtensionStateStoreInterface;
use Quire\Extension\State\PinnedState;
use Quire\Routing\ShadowedRoutes;
use Quire\Runtime\SiteReport;
use Quire\Schema\Internal\AdminLayer;
use Quire\Schema\Internal\SchemaChangeRefusedException;
use Quire\Schema\Internal\SchemaRevisions;
use Quire\Settings\Settings;
use Quire\Storage\Internal\InstalledDisks;
use Quire\Theme\Themes;
use Quire\User\UserRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The schema made in the admin: built after the site's own extend.php as code is, applied as revisions
 * in an order that never leaves the site serving a build that doesn't match the head.
 */
final class AdminSchemaTest extends KernelTestCase
{
    private Connection $connection;

    private OfflineBoot $offline;

    /** @var list<string> What the rebuilder was asked to build: the head at each call */
    private array $rebuilds = [];

    private bool $failNextRebuild = false;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->connection = $container->get(Connection::class);
        $this->connection->beginTransaction();
        $this->offline = new OfflineBoot($container->get(InstalledExtensions::class), $container->getParameter('kernel.project_dir'), 'test');
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testAnAdminTypeIsBuiltAfterTheSitesCodeAndOwnedByTheAdmin(): void
    {
        $types = $this->typesBuiltWith([self::event()]);

        self::assertSame('admin', $types['event']['owner'] ?? null);
        self::assertSame(['venue', 'seats'], $this->fieldNames($types['event']));
        self::assertSame([self::uuid(2), self::uuid(3)], array_column(array_values(\is_array($types['event']['fields'] ?? null) ? $types['event']['fields'] : []), 'id'), 'Its fields keep their documents\' IDs.');
    }

    public function testARetiredFieldIsLeftOutOfTheBuildAndARenamedOneReadsItsFormerNames(): void
    {
        $event = self::event();
        \assert(\is_array($event['fields']) && \is_array($event['fields'][0]) && \is_array($event['fields'][1]));
        $event['fields'][0] = [...$event['fields'][0], 'name' => 'place', 'formerly' => ['venue']];
        $event['fields'][1] = [...$event['fields'][1], 'retired' => true];

        $types = $this->typesBuiltWith([$event]);

        self::assertSame(['place'], $this->fieldNames($types['event']));
        $fields = \is_array($types['event']['fields'] ?? null) ? $types['event']['fields'] : [];
        self::assertSame(['venue'], \is_array($fields['place'] ?? null) ? $fields['place']['formerly'] ?? null : null);
    }

    public function testFieldsAddedToATypeOfCodeKeepItsOwner(): void
    {
        $types = $this->typesBuiltWith([['quire-schema' => 1, 'kind' => 'content-type', 'id' => self::uuid(9), 'name' => 'page', 'existing' => true, 'fields' => [self::field(10, 'subtitle')]]]);

        self::assertSame('core', $types['page']['owner'] ?? null);
        self::assertContains('subtitle', $this->fieldNames($types['page']));
        $ids = array_column(\is_array($types['page']['fields'] ?? null) ? $types['page']['fields'] : [], 'id', 'name');
        self::assertSame(self::uuid(10), $ids['subtitle'] ?? null);
    }

    public function testADocumentThatDoesntBuildIsLeftOutAndTheRestIsBuilt(): void
    {
        // "page" is core's: the admin can add fields to it, not register it again
        $taken = ['quire-schema' => 1, 'kind' => 'content-type', 'id' => self::uuid(20), 'name' => 'page', 'label' => 'Page', 'plural' => 'Pages', 'fields' => []];
        $container = $this->offline->boot([], [$taken, self::event()]);

        $problems = $container->getParameterBag()->all()[AdminLayer::PROBLEMS_PARAMETER] ?? null;
        self::assertIsArray($problems);
        self::assertCount(1, $problems);
        self::assertIsString($problems[0]);
        self::assertStringContainsString('"page" is left out', $problems[0]);
        $types = $this->types($container->getParameterBag()->all());
        self::assertSame('core', $types['page']['owner'] ?? null, 'Code keeps the name.');
        self::assertArrayHasKey('event', $types);
    }

    public function testAPinnedSiteWithTypesMadeInTheAdminReportsAnErrorAndStaysHealthy(): void
    {
        $report = self::getContainer()->get(SiteReport::class);
        $before = $report->report();
        self::assertSame([], $before['errors'], 'Nothing made in the admin.');

        // Tests run pinned, as an image does
        $this->revisions()->apply([self::event()], null, null, null, static fn (): null => null);

        $after = $report->report();
        self::assertSame(['The site is pinned ("quire.extensions.pinned"), so the content type made in the admin isn\'t built and its items can\'t be shown or edited. Stop pinning, or move it into the site\'s code.'], $after['errors']);
        self::assertSame('ok', $after['health']['status'], 'Its code\'s pages still serve: no reason to take it out of a load balancer.');
        self::assertSame([], $this->report(pinned: false)->report()['errors'], 'Built with them when not pinned.');
    }

    public function testAChangeMovingDataForMoreThanADayIsReportedAsAWarning(): void
    {
        $steps = '[{"kind": "rename", "document": "event", "field": "'.self::uuid(2).'", "from": ["venue"], "to": "place", "phase": "data", "changed": 0}]';
        $insert = "INSERT INTO quire.schema_revision (status, documents, steps, created_at, applied_at) VALUES ('applied', '[]', CAST(? AS jsonb), ?, ?)";
        $hoursAgo = static fn (int $hours): string => new NativeClock()->now()->modify(\sprintf('-%d hours', $hours))->format('Y-m-d H:i:sP');
        $this->connection->executeStatement($insert, [$steps, $hoursAgo(23), $hoursAgo(23)]);
        self::assertSame([], $this->report()->report()['warnings'], 'Not yet.');

        $this->connection->executeStatement($insert, [$steps, $hoursAgo(25), $hoursAgo(25)]);
        self::assertSame(['A change to the schema made in the admin has been moving data for more than a day. Check that background jobs run ("bin/console messenger:consume"), and look for errors in the log: the change finishes on its own once they do.'], $this->report()->report()['warnings']);

        $this->connection->executeStatement("UPDATE quire.schema_revision SET steps = jsonb_set(steps, '{0,phase}', '\"done\"')");
        self::assertSame([], $this->report()->report()['warnings'], 'Finished.');
    }

    public function testADocumentOfAKindNoExtensionProvidesIsLeftOutAndKept(): void
    {
        // A form while forms are disabled: same name as a content type, which is fine for another kind
        $form = ['quire-schema' => 1, 'kind' => 'form', 'id' => self::uuid(40), 'name' => 'event', 'fields' => [['id' => self::uuid(41), 'name' => 'email', 'type' => 'quire-forms.email', 'label' => 'Email', 'privacy' => ['category' => 'contact']]]];
        $container = $this->offline->boot([], [$form, self::event()]);

        self::assertSame(['"event" is left out: it\'s a "form", which no enabled extension provides.'], $container->getParameterBag()->all()[AdminLayer::PROBLEMS_PARAMETER] ?? null);
        self::assertArrayHasKey('event', $this->types($container->getParameterBag()->all()), 'The content type of the same name is built.');

        $revisions = $this->revisions();
        $this->expectException(SchemaChangeRefusedException::class);
        $this->expectExceptionMessageIsOrContains('no enabled extension provides');
        $revisions->apply([$form], null, null, null, static fn (): null => null);
    }

    public function testAChangeMayLeaveADocumentOfAKindNoExtensionProvidesAsItWas(): void
    {
        $form = ['quire-schema' => 1, 'kind' => 'form', 'id' => self::uuid(40), 'name' => 'signup', 'fields' => [['id' => self::uuid(41), 'name' => 'email', 'type' => 'quire-forms.email', 'label' => 'Email']]];
        // Made while forms were enabled
        $head = $this->connection->fetchOne("INSERT INTO quire.schema_revision (status, documents, steps, created_at, applied_at) VALUES ('applied', CAST(? AS jsonb), '[]', now(), now()) RETURNING id", [json_encode([$form, self::event()], \JSON_THROW_ON_ERROR)]);
        $this->connection->executeStatement('INSERT INTO quire.schema_head (singleton, revision_id) VALUES (TRUE, ?)', [$head]);
        \assert(\is_string($head));
        $revisions = $this->revisions();

        $changed = [...$form, 'fields' => [[...$form['fields'][0], 'label' => 'Your email']]];
        try {
            $revisions->apply([$changed, self::event()], $head, null, null, static fn (): null => null);
            self::fail('A document changed now must build.');
        } catch (SchemaChangeRefusedException $e) {
            self::assertSame(['"signup" is left out: it\'s a "form", which no enabled extension provides.'], $e->problems);
        }

        $id = $revisions->apply([$form, [...self::event(), 'label' => 'Gathering']], $head, null, null, static fn (): null => null);

        $json = $this->connection->fetchOne('SELECT documents FROM quire.schema_revision WHERE id = ?', [$id]);
        self::assertIsString($json);
        $documents = json_decode($json, true);
        self::assertIsArray($documents);
        self::assertEquals($form, $documents[0], 'Kept as it was, for when forms are enabled again.');
    }

    public function testTwoDocumentsOfOneKindCantShareAName(): void
    {
        $twin = [...self::event(), 'id' => self::uuid(50), 'fields' => []];

        self::assertStringContainsString('is used once', implode(' ', AdminLayer::problems([self::event(), $twin], SchemaKinds::instances(self::getContainer()->getParameter(SchemaKinds::PARAMETER)))));
    }

    public function testTypesLeftOutOfTheBuildAreReportedAsWarnings(): void
    {
        $report = $this->report(schemaProblems: ['"event" is left out: the field type "quire-media.file" isn\'t registered']);

        self::assertSame(['Something made in the admin (a content type or form) isn\'t built, so it can\'t be used ("event" is left out: the field type "quire-media.file" isn\'t registered). Enable what it needs again, or change it in the admin.'], $report->report()['warnings']);
    }

    public function testApplyingBuildsWithTheNewHeadAndRecordsIt(): void
    {
        $revisions = $this->revisions();

        $id = $revisions->apply([self::event()], null, null, 'Events', static fn (): null => null);

        self::assertSame([$id], $this->rebuilds, 'Rebuilt once, after the head moved.');
        self::assertSame($id, $revisions->head()[0]);
        self::assertSame('applied', $this->connection->fetchOne('SELECT status FROM quire.schema_revision WHERE id = ?', [$id]));
        self::assertSame($id, CompileTimeState::schemaHeadIn($this->connection)[0], 'What the next build reads.');
        self::assertEquals(1, $this->connection->fetchOne("SELECT COUNT(*) FROM quire.audit_entry WHERE action = 'schema.apply' AND subject_id = ?", [$id]));
    }

    public function testAChangeThatWouldntBuildIsRefusedBeforeAnythingIsWritten(): void
    {
        $revisions = $this->revisions();
        $taken = ['quire-schema' => 1, 'kind' => 'content-type', 'id' => self::uuid(20), 'name' => 'page', 'label' => 'Page', 'plural' => 'Pages', 'fields' => []];

        try {
            $revisions->apply([$taken], null, null, null, static fn (): null => null);
            self::fail('Refused.');
        } catch (SchemaChangeRefusedException $e) {
            self::assertStringContainsString('already registered', implode(' ', $e->problems));
        }

        self::assertSame([], $this->rebuilds);
        self::assertEquals(0, $this->connection->fetchOne('SELECT COUNT(*) FROM quire.schema_revision'));
    }

    public function testAChangeMadeOnAnOlderHeadIsRefused(): void
    {
        $revisions = $this->revisions();
        $first = $revisions->apply([self::event()], null, null, null, static fn (): null => null);

        $this->expectException(SchemaChangeRefusedException::class);
        $this->expectExceptionMessageIsOrContains('changed since this change was started');

        try {
            $revisions->apply([], null, null, null, static fn (): null => null);
        } finally {
            self::assertSame($first, $revisions->head()[0]);
        }
    }

    public function testAFailedRebuildPutsTheHeadBackAndRebuildsAsBefore(): void
    {
        $revisions = $this->revisions();
        $first = $revisions->apply([self::event()], null, null, null, static fn (): null => null);
        $this->failNextRebuild = true;

        try {
            $revisions->apply([self::event(), ['quire-schema' => 1, 'kind' => 'content-type', 'id' => self::uuid(30), 'name' => 'talk', 'label' => 'Talk', 'plural' => 'Talks', 'fields' => []]], $first, null, null, static fn (): null => null);
            self::fail('The rebuild failed.');
        } catch (RebuildFailedException) {
        }

        self::assertSame($first, $revisions->head()[0]);
        self::assertSame($first, end($this->rebuilds), 'Rebuilt again with the previous head.');
        self::assertSame(['applied', 'failed'], $this->connection->fetchFirstColumn('SELECT status FROM quire.schema_revision ORDER BY created_at'));
    }

    /**
     * Documents are untrusted input: whatever the shape, they're reported, never built.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('hostileDocuments')]
    public function testHostileDocumentsAreRefused(mixed $documents, string $problem): void
    {
        self::assertStringContainsString($problem, implode(' ', AdminLayer::problems($documents, SchemaKinds::instances(self::getContainer()->getParameter(SchemaKinds::PARAMETER)))));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function hostileDocuments(): iterable
    {
        $event = self::event();

        yield 'not a list' => [['a' => $event], 'list of documents'];
        yield 'unknown key' => [[[...$event, 'class' => 'App\\Evil']], 'keys Quire doesn\'t know: class'];
        yield 'newer format' => [[[...$event, 'quire-schema' => 2]], 'format this version'];
        yield 'no kind' => [[array_diff_key($event, ['kind' => true])], 'needs a "kind"'];
        yield 'a kind with a path' => [[[...$event, 'kind' => '../form']], 'needs a "kind"'];
        yield 'name with a path' => [[[...$event, 'name' => '../event']], 'name starts with a lowercase letter'];
        yield 'same ID twice' => [[$event, [...$event, 'name' => 'other']], 'ID of its own'];
        yield 'reserved field name' => [[[...$event, 'fields' => [self::field(2, 'status')]]], 'item\'s own properties'];
        yield 'file field' => [[[...$event, 'fields' => [[...self::field(2, 'flyer'), 'type' => 'quire-media.file']]]], 'one of these types'];
        yield 'json field' => [[[...$event, 'fields' => [[...self::field(2, 'data'), 'type' => 'json']]]], 'one of these types'];
        yield 'control character' => [[[...$event, 'label' => "Ev\u{0000}ent"]], 'label'];
        yield 'too many fields' => [[[...$event, 'fields' => array_map(static fn (int $i): array => self::field(100 + $i, 'f'.$i), range(1, 101))]], 'up to 100 fields'];
        yield 'infinite bound' => [[[...$event, 'fields' => [[...self::field(2, 'n'), 'type' => 'float', 'options' => ['min' => \INF]]]]], '"min" is a number'];
        yield 'existing with a label' => [[[...$event, 'existing' => true]], 'has no "label"'];
        yield 'own former name' => [[[...$event, 'fields' => [[...self::field(2, 'venue'), 'formerly' => ['venue']]]]], 'former names are up to 5'];
        yield 'too many former names' => [[[...$event, 'fields' => [[...self::field(2, 'venue'), 'formerly' => ['a', 'b', 'c', 'd', 'e', 'f']]]]], 'former names are up to 5'];
        yield 'former name not a name' => [[[...$event, 'fields' => [[...self::field(2, 'venue'), 'formerly' => ['Robert\'); DROP TABLE']]]]], 'former names are up to 5'];
        yield 'retired not a bool' => [[[...$event, 'fields' => [[...self::field(2, 'venue'), 'retired' => 'yes']]]], '"retired" is true or false'];
    }

    /**
     * @param list<mixed> $documents
     *
     * @return array<string, array<mixed>>
     */
    private function typesBuiltWith(array $documents): array
    {
        $parameters = $this->offline->boot([], $documents)->getParameterBag()->all();
        self::assertSame([], $parameters[AdminLayer::PROBLEMS_PARAMETER] ?? null);

        return $this->types($parameters);
    }

    /**
     * @param array<mixed> $parameters
     *
     * @return array<string, array<mixed>>
     */
    private function types(array $parameters): array
    {
        $types = [];

        foreach (\is_array($parameters[ContentTypeRegistry::PARAMETER] ?? null) ? $parameters[ContentTypeRegistry::PARAMETER] : [] as $id => $type) {
            if (\is_string($id) && \is_array($type)) {
                $types[$id] = $type;
            }
        }

        return $types;
    }

    /**
     * @param array<mixed> $type
     *
     * @return list<mixed>
     */
    private function fieldNames(array $type): array
    {
        return array_column(\is_array($type['fields'] ?? null) ? $type['fields'] : [], 'name');
    }

    /**
     * @param list<string> $schemaProblems
     */
    private function report(bool $pinned = true, array $schemaProblems = []): SiteReport
    {
        $container = self::getContainer();

        return new SiteReport(
            installed: $container->get(InstalledExtensions::class),
            extensions: $container->get(ExtensionManager::class),
            themes: $container->get(Themes::class),
            settings: $container->get(Settings::class),
            users: $container->get(UserRepository::class),
            migrations: $container->get(MigrationsFactory::SERVICE),
            checks: [],
            environment: 'test',
            siteUri: 'https://example.org',
            disks: $container->get(InstalledDisks::class),
            connection: $this->connection,
            pinnedState: $container->get(PinnedState::class),
            shadowedRoutes: $container->get(ShadowedRoutes::class),
            clock: new NativeClock(),
            pinned: $pinned,
            schemaProblems: $schemaProblems,
        );
    }

    private function revisions(): SchemaRevisions
    {
        $test = $this;
        $rebuilder = new readonly class($test) implements AppRebuilderInterface {
            public function __construct(private AdminSchemaTest $test)
            {
            }

            public function rebuild(bool $migrate, \Closure $output): void
            {
                $this->test->rebuilt();
            }
        };
        $extensions = new class implements ExtensionStateStoreInterface {
            public function enabledIds(): array
            {
                return [];
            }

            public function readOnlyReason(): ?string
            {
                return null;
            }

            public function enable(array $ids): void
            {
            }

            public function disable(array $ids): void
            {
            }
        };

        return new SchemaRevisions($this->connection, new NativeClock(), $this->offline, $extensions, $rebuilder, self::getContainer()->get(AuditLog::class), self::getContainer()->get(MessageBusInterface::class), kinds: self::getContainer()->getParameter(SchemaKinds::PARAMETER));
    }

    /**
     * @internal Called by the fake rebuilder
     */
    public function rebuilt(): void
    {
        $this->rebuilds[] = (string) CompileTimeState::schemaHeadIn($this->connection)[0];

        if ($this->failNextRebuild) {
            $this->failNextRebuild = false;

            throw new RebuildFailedException('The build failed.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function event(): array
    {
        return ['quire-schema' => 1, 'kind' => 'content-type', 'id' => self::uuid(1), 'name' => 'event', 'label' => 'Event', 'plural' => 'Events', 'capabilities' => ['listable'], 'fields' => [
            self::field(2, 'venue', options: ['maxLength' => 120]),
            [...self::field(3, 'seats'), 'type' => 'int', 'options' => ['min' => 1]],
        ]];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function field(int $n, string $name, array $options = []): array
    {
        return ['id' => self::uuid($n), 'name' => $name, 'type' => 'string', 'label' => ucfirst($name), 'help' => null, 'required' => false, 'options' => $options];
    }

    private static function uuid(int $n): string
    {
        return \sprintf('00000000-0000-4000-8000-%012d', $n);
    }
}
