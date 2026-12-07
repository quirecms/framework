<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Psr\Clock\ClockInterface;
use Quire\Admin\Controller\SchemaController;
use Quire\Admin\Schema\SchemaProblems;
use Quire\Admin\Security\ConfirmGuard;
use Quire\Audit\AuditLog;
use Quire\Extend\SchemaKinds;
use Quire\Extension\Boot\OfflineBoot;
use Quire\Extension\Rebuild\AppRebuilderInterface;
use Quire\Extension\State\ExtensionStateStoreInterface;
use Quire\Schema\Internal\ContentFieldsParticipant;
use Quire\Schema\Internal\SchemaRevisions;
use Quire\Testing\AdminTestCase;
use Quire\User\CurrentUser;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The content type builder: for those who may change the schema, read-only while the site is pinned (as
 * tests run), and otherwise applying each change as a revision, after the person confirmed it's them.
 */
final class SchemaBuilderTest extends AdminTestCase
{
    /** @var list<string> Rebuilds asked for */
    private array $rebuilds = [];

    public function testOnlyThoseWhoMayChangeTheSchemaSeeTheBuilder(): void
    {
        $this->signIn('editor');

        foreach (['/admin/schema', '/admin/schema/types/new'] as $page) {
            $this->client->request('GET', $page);
            self::assertResponseStatusCodeSame(403, $page);
        }

        $this->signIn('admin');
        $crawler = $this->client->request('GET', '/admin/settings');
        self::assertCount(1, $crawler->filter('.section-switch a[href="/admin/schema"]'), 'Among the site\'s pages.');
    }

    public function testAPinnedSiteShowsTheBuilderReadOnly(): void
    {
        $this->signIn('admin');
        $this->confirmedAgo(0);

        $crawler = $this->client->request('GET', '/admin/schema');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('The site is pinned', $crawler->filter('.q-notice--warning')->text());
        self::assertCount(0, $crawler->filter('a[href="/admin/schema/types/new"]'), 'Nothing to add.');

        $crawler = $this->client->request('GET', '/admin/schema/types/new');
        self::assertCount(1, $crawler->filter('fieldset[disabled]'));
        self::assertCount(0, $crawler->filter('form.schema-form button[type="submit"]'));

        $this->client->request('POST', '/admin/schema/types/new', ['_token' => $this->csrfToken('quire_admin_schema'), 'name' => 'event', 'label' => 'Event', 'plural' => 'Events']);
        self::assertResponseStatusCodeSame(403);
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.schema_revision'));
    }

    public function testChangesAskTheAdminToConfirmItsThemFirst(): void
    {
        $this->unpinned();
        $this->signIn('admin');
        $this->confirmedAgo(null);

        $this->client->request('GET', '/admin/schema/types/new');
        self::assertResponseRedirects();
        self::assertStringStartsWith('/admin/confirm', (string) $this->client->getResponse()->headers->get('Location'));

        $this->client->request('POST', '/admin/schema/types/new', $this->event());
        self::assertResponseRedirects();
        self::assertSame([], $this->rebuilds, 'Nothing applied.');
    }

    public function testATypeIsMadeThenAFieldRenamedKeepingItsId(): void
    {
        $this->unpinned();
        $this->signIn('admin');
        $this->confirmedAgo(0);

        $crawler = $this->client->request('GET', '/admin/schema/types/new');
        self::assertStringContainsString('anyone who visits the site can see them', $crawler->filter('.schema-visibility')->text(), 'Who sees its items.');

        $this->client->request('POST', '/admin/schema/types/new', $this->event());
        self::assertResponseRedirects('/admin/schema');
        self::assertCount(1, $this->rebuilds);
        $documents = $this->head();
        self::assertSame('event', $documents[0]['name'] ?? null);
        $fields = $documents[0]['fields'] ?? [];
        \assert(\is_array($fields) && \is_array($fields[0] ?? null) && \is_array($fields[1] ?? null));
        self::assertSame(['venue', 'seats'], [$fields[0]['name'] ?? null, $fields[1]['name'] ?? null], 'In the order given.');
        self::assertSame(['maxLength' => 120], $fields[0]['options'] ?? null);
        $venue = $fields[0]['id'] ?? null;
        self::assertIsString($venue);

        $crawler = $this->client->request('GET', '/admin/schema');
        self::assertStringContainsString('Event', $crawler->filter('table')->text());

        $crawler = $this->client->request('GET', '/admin/schema/types/event');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form.schema-form')->form();
        $form['fields[0][name]'] = 'place';
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/schema');

        $fields = $this->head()[0]['fields'] ?? [];
        \assert(\is_array($fields) && \is_array($fields[0] ?? null));
        self::assertSame([$venue, 'place', ['venue']], [$fields[0]['id'] ?? null, $fields[0]['name'] ?? null, $fields[0]['formerly'] ?? null], 'Renamed, not replaced: its values move.');
        self::assertAudited(SchemaRevisions::AUDIT_ACTION);

        $crawler = $this->client->request('GET', '/admin/schema');
        self::assertStringContainsString('still moving data', $crawler->filter('.q-notice--info')->text());
    }

    public function testAFieldIdTheTypeDidntHaveMakesANewField(): void
    {
        $this->unpinned();
        $this->signIn('admin');
        $this->confirmedAgo(0);
        $this->client->request('POST', '/admin/schema/types/new', $this->event());
        $fields = $this->head()[0]['fields'] ?? [];
        \assert(\is_array($fields) && \is_array($fields[0] ?? null) && \is_string($fields[0]['id'] ?? null));
        $venue = $fields[0]['id'];

        // Another type's field ID, posted for a new type's field: it isn't adopted
        $base = $this->connection()->fetchOne('SELECT revision_id FROM quire.schema_head');
        \assert(\is_string($base));
        $talk = array_replace($this->event(), ['base' => $base, 'name' => 'talk', 'label' => 'Talk', 'plural' => 'Talks', 'fields' => [['id' => $venue, 'name' => 'room', 'label' => 'Room', 'type' => 'string', 'order' => '1']]]);
        $this->client->request('POST', '/admin/schema/types/new', $talk);
        self::assertResponseRedirects('/admin/schema');

        $ids = [];

        foreach ($this->head() as $document) {
            foreach ((array) ($document['fields'] ?? []) as $field) {
                \assert(\is_array($field));
                $ids[] = \is_string($field['id'] ?? null) ? $field['id'] : '';
            }
        }

        self::assertCount(3, $ids);
        self::assertCount(3, array_unique($ids), 'The room field got an ID of its own.');
    }

    public function testSavingATypeLeavesAnotherKindsDocumentOfTheSameNameAsItIs(): void
    {
        // Made by an extension that isn't enabled here: a document of a kind the builder doesn't edit
        $form = ['quire-schema' => 1, 'kind' => 'form', 'id' => '0199a0f0-0000-7000-8000-000000000001', 'name' => 'event', 'label' => 'Sign up for the event', 'fields' => [['id' => '0199a0f0-0000-7000-8000-00000000000a', 'name' => 'email', 'type' => 'quire-forms.email', 'label' => 'Email']]];
        $revision = $this->connection()->fetchOne("INSERT INTO quire.schema_revision (status, documents, steps, created_at, applied_at) VALUES ('applied', CAST(? AS jsonb), '[]', now(), now()) RETURNING id", [json_encode([$form], \JSON_THROW_ON_ERROR)]);
        $this->connection()->executeStatement('INSERT INTO quire.schema_head (singleton, revision_id) VALUES (TRUE, ?) ON CONFLICT (singleton) DO UPDATE SET revision_id = EXCLUDED.revision_id', [$revision]);
        $this->unpinned();
        $this->signIn('admin');
        $this->confirmedAgo(0);

        $crawler = $this->client->request('GET', '/admin/schema');
        self::assertStringNotContainsString('Sign up for the event', $crawler->filter('main')->text(), 'The builder lists content types only.');

        $this->client->request('POST', '/admin/schema/types/new', [...$this->event(), 'base' => $revision]);
        self::assertResponseRedirects('/admin/schema');

        $documents = $this->head();
        self::assertCount(2, $documents);
        self::assertSame(['form', 'content-type'], array_column($documents, 'kind'));
        self::assertEquals($form, $documents[0], 'Untouched.');
    }

    public function testWhatTheFormSaysIsCheckedAsUntrustedInput(): void
    {
        $this->unpinned();
        $this->signIn('admin');
        $this->confirmedAgo(0);

        foreach ([
            'reserved name' => [['fields' => [['name' => 'title', 'label' => 'Title', 'type' => 'string']]], 'item\'s own properties'],
            'unknown type' => [['fields' => [['name' => 'data', 'label' => 'Data', 'type' => 'json']]], 'one of these types'],
            'script label' => [['label' => "Ev\u{0007}ent"], 'needs a "label"'],
            'bad name' => [['name' => 'Robert\'); DROP'], 'starts with a lowercase letter'],
            'bad length' => [['fields' => [['name' => 'venue', 'label' => 'Venue', 'type' => 'string', 'maxLength' => 'lots']]], '"maxLength" is a whole number'],
        ] as $case => [$change, $problem]) {
            $crawler = $this->client->request('POST', '/admin/schema/types/new', array_replace($this->event(), $change));
            self::assertResponseStatusCodeSame(422, $case);
            self::assertStringContainsString($problem, $crawler->filter('.q-error-summary')->text(), $case);
        }

        self::assertSame([], $this->rebuilds);
    }

    public function testARetiredFieldsValuesAreRemovedOnceTheAdminTypesItsName(): void
    {
        $this->unpinned();
        $this->signIn('admin');
        $this->confirmedAgo(0);
        $this->client->request('POST', '/admin/schema/types/new', $this->event());
        $crawler = $this->client->request('GET', '/admin/schema/types/event');
        $form = $crawler->filter('form.schema-form')->form();
        $retired = $form['fields[1][retired]'];
        \assert($retired instanceof ChoiceFormField);
        $retired->tick();
        $this->client->submit($form);
        $fields = $this->head()[0]['fields'] ?? [];
        \assert(\is_array($fields) && \is_array($fields[1] ?? null) && \is_string($fields[1]['id'] ?? null));
        $seats = $fields[1]['id'];
        $this->connection()->executeStatement("INSERT INTO quire.content (type, status, locale, title, slug, path, body_format, fields, created_at, updated_at) VALUES ('event', 'draft', 'en', 'Talk', 'talk', '/talk', 'markdown', '{\"seats\": 40}', now(), now())");

        $crawler = $this->client->request('GET', '/admin/schema/types/event');
        $purge = \sprintf('/admin/schema/types/event/fields/%s/purge', $seats);
        self::assertCount(1, $crawler->filter(\sprintf('a[href="%s"]', $purge)));

        $crawler = $this->client->request('GET', $purge);
        self::assertStringContainsString('1 item, revision or pending change holds a value', $crawler->filter('.q-notice--warning')->text(), 'What it deletes.');

        $this->client->submit($crawler->filter('form.settings-form')->form(['confirm' => 'venue']));
        self::assertResponseStatusCodeSame(422);

        // Without a fresh confirmation that it's them, the right name removes nothing
        $crawler = $this->client->request('GET', $purge);
        $form = $crawler->filter('form.settings-form')->form(['confirm' => 'seats']);
        $revisions = $this->connection()->fetchOne('SELECT count(*) FROM quire.schema_revision');
        $this->confirmedAgo(null);
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertStringStartsWith('/admin/confirm', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertEquals($revisions, $this->connection()->fetchOne('SELECT count(*) FROM quire.schema_revision'), 'No revision recorded.');
        $this->runJobs();
        self::assertSame('{"seats": 40}', $this->connection()->fetchOne("SELECT fields::text FROM quire.content WHERE slug = 'talk'"));
        $this->confirmedAgo(0);

        $crawler = $this->client->request('GET', $purge);
        $this->client->submit($crawler->filter('form.settings-form')->form(['confirm' => 'seats']));
        self::assertResponseRedirects('/admin/schema');
        self::assertAudited(SchemaRevisions::PURGE_AUDIT_ACTION);

        $this->runJobs();
        self::assertSame('{}', $this->connection()->fetchOne("SELECT fields::text FROM quire.content WHERE slug = 'talk'"));
    }

    public function testTypesTheBuildLeavesOutAreABannerForThoseWhoMayChangeThem(): void
    {
        self::getContainer()->set(SchemaProblems::class, new SchemaProblems($this->service(Security::class), ['"event" is left out: the extension it needs is disabled']));

        $this->signIn('editor');
        $crawler = $this->client->request('GET', '/admin');
        self::assertStringNotContainsString('left out', $crawler->filter('main')->text());

        $this->signIn('admin');
        $crawler = $this->client->request('GET', '/admin');
        self::assertStringContainsString('"event" is left out: the extension it needs is disabled', $crawler->filter('main .q-notice--warning')->text());
    }

    /**
     * @internal Called by the fake rebuilder
     */
    public function rebuilt(): void
    {
        $this->rebuilds[] = 'rebuild';
    }

    /**
     * The builder as on a site that isn't pinned, with a rebuilder that only records.
     */
    private function unpinned(): void
    {
        $test = $this;
        $rebuilder = new readonly class($test) implements AppRebuilderInterface {
            public function __construct(private SchemaBuilderTest $test)
            {
            }

            public function rebuild(bool $migrate, \Closure $output): void
            {
                $this->test->rebuilt();
            }
        };
        $revisions = new SchemaRevisions($this->connection(), $this->service(ClockInterface::class), $this->service(OfflineBoot::class), $this->service(ExtensionStateStoreInterface::class), $rebuilder, $this->service(AuditLog::class), $this->service(MessageBusInterface::class), kinds: self::getContainer()->getParameter(SchemaKinds::PARAMETER));
        $container = self::getContainer();
        $container->set(SchemaRevisions::class, $revisions);
        $container->set(SchemaController::class, new SchemaController(
            $revisions,
            new ContentFieldsParticipant($this->connection()),
            $this->service(CurrentUser::class),
            $this->service(Security::class),
            $this->service(UrlGeneratorInterface::class),
            $this->service(CsrfTokenManagerInterface::class),
            $this->service(TranslatorInterface::class),
            $this->service(Environment::class),
            $this->service(ConfirmGuard::class),
            pinned: false,
            problems: [],
        ));
    }

    /**
     * @return array<string, mixed> The form's values for a new event type
     */
    private function event(): array
    {
        return [
            '_token' => $this->csrfToken('quire_admin_schema'),
            'base' => '',
            'name' => 'event',
            'label' => 'Event',
            'plural' => 'Events',
            'capabilities' => ['listable'],
            'fields' => [
                ['name' => 'seats', 'label' => 'Seats', 'type' => 'int', 'order' => '2', 'min' => '1'],
                ['name' => 'venue', 'label' => 'Venue', 'type' => 'string', 'order' => '1', 'maxLength' => '120'],
                ['name' => '', 'label' => '', 'type' => 'string', 'order' => '3'],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function head(): array
    {
        $json = $this->connection()->fetchOne('SELECT r.documents FROM quire.schema_head h JOIN quire.schema_revision r ON r.id = h.revision_id');
        \assert(\is_string($json));
        $documents = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($documents) && array_is_list($documents));
        /** @var list<array<string, mixed>> $list */
        $list = $documents;

        return $list;
    }
}
