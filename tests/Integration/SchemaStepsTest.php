<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Quire\Audit\AuditLog;
use Quire\Extend\SchemaKinds;
use Quire\Extension\Boot\CompileTimeState;
use Quire\Extension\Boot\OfflineBoot;
use Quire\Extension\InstalledExtensions;
use Quire\Extension\Rebuild\AppRebuilderInterface;
use Quire\Extension\Rebuild\RebuildFailedException;
use Quire\Extension\State\ExtensionStateStoreInterface;
use Quire\Schema\Internal\ContentFieldsParticipant;
use Quire\Schema\Internal\SchemaChangeRefusedException;
use Quire\Schema\Internal\SchemaRevisions;
use Quire\Schema\Internal\SchemaStepRunner;
use Quire\Schema\Internal\SchemaSteps;
use Quire\Schema\SchemaDataParticipantInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Renaming and purging fields of types made in the admin: the data moves in the background, in batches
 * that survive being stopped, and a second revision finishes the change once it has moved.
 */
final class SchemaStepsTest extends KernelTestCase
{
    private Connection $connection;

    private SchemaRevisions $revisions;

    /** @var list<string> The head at each rebuild */
    private array $rebuilds = [];

    private bool $failNextRebuild = false;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->connection = $container->get(Connection::class);
        $this->connection->beginTransaction();
        $test = $this;
        $rebuilder = new readonly class($test) implements AppRebuilderInterface {
            public function __construct(private SchemaStepsTest $test)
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
        $offline = new OfflineBoot($container->get(InstalledExtensions::class), $container->getParameter('kernel.project_dir'), 'test');
        $this->revisions = new SchemaRevisions($this->connection, new NativeClock(), $offline, $extensions, $rebuilder, $container->get(AuditLog::class), $container->get(MessageBusInterface::class), kinds: self::getContainer()->getParameter(SchemaKinds::PARAMETER));
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testARenameMovesTheDataAndThenFinishesWithoutTheFormerName(): void
    {
        $first = $this->apply([$this->event('venue')], null);
        $moved = [$this->item(['venue' => 'Hall']), $this->item(['venue' => 'Room']), $this->item([])];

        $expand = $this->apply([$this->event('place', formerly: ['venue'])], $first);

        // Former names come from the head, whatever the change said
        self::assertSame(['venue'], $this->field($expand)['formerly'] ?? null);
        self::assertEquals([['action' => 'rename', 'kind' => 'content-type', 'document' => 'event', 'field' => $this->uuid(2), 'from' => ['venue'], 'to' => 'place', 'phase' => 'data', 'changed' => 0]], $this->steps($expand));
        self::assertEquals(1, $this->connection->fetchOne("SELECT count(*) FROM quire.job WHERE body LIKE '%ApplySchemaSteps%'"), 'The job is sent.');

        self::assertTrue($this->runner(batch: 1)->run(static fn (): null => null));

        self::assertSame(['place' => 'Hall'], $this->fields($moved[0]));
        self::assertSame(['place' => 'Room'], $this->fields($moved[1]));
        self::assertSame('done', $this->steps($expand)[0]['phase']);
        self::assertSame(2, $this->steps($expand)[0]['changed']);
        $contract = (string) $this->revisions->head()[0];
        self::assertNotSame($expand, $contract);
        self::assertSame($contract, end($this->rebuilds), 'Rebuilt with the finished change.');
        self::assertArrayNotHasKey('formerly', $this->field($contract));
        self::assertSame([], $this->revisions->openSteps());
    }

    public function testARunStoppedMidwayResumesWithoutLosingOrDoublingAValue(): void
    {
        $first = $this->apply([$this->event('venue')], null);
        $items = array_map(fn (int $n): string => $this->item(['venue' => 'Hall '.$n]), range(1, 5));
        $expand = $this->apply([$this->event('place')], $first);
        $stopping = new class($this->connection) implements SchemaDataParticipantInterface {
            private int $calls = 0;

            public function __construct(private readonly Connection $connection)
            {
            }

            public function count(string $kind, string $document, array $names): int
            {
                return new ContentFieldsParticipant($this->connection)->count($kind, $document, $names);
            }

            public function rename(string $kind, string $document, array $from, string $to, int $limit): int
            {
                if (++$this->calls > 2) {
                    throw new \RuntimeException('The worker was stopped.');
                }

                return new ContentFieldsParticipant($this->connection)->rename($kind, $document, $from, $to, $limit);
            }

            public function purge(string $kind, string $document, array $names, int $limit): int
            {
                return 0;
            }
        };

        try {
            $this->runner([$stopping], batch: 2)->run(static fn (): null => null);
            self::fail('Stopped.');
        } catch (\RuntimeException) {
        }

        self::assertSame(4, $this->steps($expand)[0]['changed'], 'Progress was saved after each batch.');
        self::assertSame('data', $this->steps($expand)[0]['phase']);

        $this->runner(batch: 2)->run(static fn (): null => null);

        foreach ($items as $n => $item) {
            self::assertSame(['place' => 'Hall '.($n + 1)], $this->fields($item));
        }

        self::assertSame(5, $this->steps($expand)[0]['changed']);
        self::assertSame('done', $this->steps($expand)[0]['phase']);
    }

    public function testAFinishingBuildThatFailsLeavesTheSiteReadingEveryNameAndIsTriedAgain(): void
    {
        $first = $this->apply([$this->event('venue')], null);
        $this->item(['venue' => 'Hall']);
        $expand = $this->apply([$this->event('place')], $first);
        $this->failNextRebuild = true;

        self::assertTrue($this->runner()->run(static fn (): null => null));

        self::assertSame($expand, $this->revisions->head()[0], 'Back on the revision that reads both names.');
        self::assertSame('contract', $this->steps($expand)[0]['phase']);
        self::assertSame(['applied', 'applied', 'failed'], $this->connection->fetchFirstColumn('SELECT status FROM quire.schema_revision ORDER BY created_at, id'));

        $this->runner()->run(static fn (): null => null);

        self::assertSame('done', $this->steps($expand)[0]['phase']);
        self::assertNotSame($expand, $this->revisions->head()[0]);
    }

    public function testOtherChangesWaitUntilTheDataHasMovedButUndoingTheRenameDoesnt(): void
    {
        $first = $this->apply([$this->event('venue')], null);
        $item = $this->item(['venue' => 'Hall']);
        $expand = $this->apply([$this->event('place')], $first);

        try {
            $this->apply([$this->event('place', label: 'Where')], $expand);
            self::fail('Refused.');
        } catch (SchemaChangeRefusedException $e) {
            self::assertStringContainsString('still moving', implode(' ', $e->problems));
        }

        try {
            $this->revisions->purge('content-type', 'event', $this->uuid(2), $expand, null, null, static fn (): null => null);
            self::fail('Refused.');
        } catch (SchemaChangeRefusedException $e) {
            self::assertStringContainsString('still moving', implode(' ', $e->problems));
        }

        // Undone halfway: some values under each name
        $this->connection->executeStatement("UPDATE quire.content SET fields = '{\"place\": \"Hall\"}' WHERE id = ?", [$item]);
        $undo = $this->apply([$this->event('venue')], $expand);

        self::assertSame('cancelled', $this->steps($expand)[0]['phase']);
        self::assertEquals([['action' => 'rename', 'kind' => 'content-type', 'document' => 'event', 'field' => $this->uuid(2), 'from' => ['place'], 'to' => 'venue', 'phase' => 'data', 'changed' => 0]], $this->steps($undo));

        $this->runner()->run(static fn (): null => null);

        self::assertSame(['venue' => 'Hall'], $this->fields($item));
        self::assertSame([], $this->revisions->openSteps());
    }

    public function testAPurgeRemovesARetiredFieldsValuesEverywhereAndThenTheField(): void
    {
        $first = $this->apply([$this->event('venue')], null);
        $item = $this->item(['venue' => 'Hall', 'seats' => 3]);
        $this->connection->executeStatement('INSERT INTO quire.content_revision (content_id, content_version, title, body, body_format, fields, created_at) SELECT id, version, title, body, body_format, fields, now() FROM quire.content WHERE id = ?', [$item]);

        try {
            $this->revisions->purge('content-type', 'event', $this->uuid(2), $first, null, null, static fn (): null => null);
            self::fail('Refused.');
        } catch (SchemaChangeRefusedException $e) {
            self::assertStringContainsString('Retire it first', implode(' ', $e->problems));
        }

        $retired = $this->apply([$this->event('venue', retired: true)], $first);
        $purge = $this->revisions->purge('content-type', 'event', $this->uuid(2), $retired, null, 'Remove venues', static fn (): null => null);
        $this->runner()->run(static fn (): null => null);

        self::assertSame(['seats' => 3], $this->fields($item));
        self::assertSame('{"seats": 3}', $this->connection->fetchOne('SELECT fields::text FROM quire.content_revision WHERE content_id = ?', [$item]), 'Kept revisions too.');
        self::assertSame('done', $this->steps($purge)[0]['phase']);
        self::assertSame([], $this->field((string) $this->revisions->head()[0]), 'The field is gone.');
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

    public function testARenameIsTheDocumentOfItsKindOnly(): void
    {
        $content = $this->event('venue');
        $form = ['quire-schema' => 1, 'kind' => 'form', 'id' => $this->uuid(8), 'name' => 'event', 'fields' => [['id' => $this->uuid(9), 'name' => 'venue', 'type' => 'string', 'label' => 'Venue']]];
        $renamed = $form;
        $renamed['fields'][0]['name'] = 'place';

        [$documents, $steps] = SchemaSteps::derive([$content, $form], [$content, $renamed]);

        self::assertSame([['action' => 'rename', 'kind' => 'form', 'document' => 'event', 'field' => $this->uuid(9), 'from' => ['venue'], 'to' => 'place', 'phase' => 'data', 'changed' => 0]], $steps);
        self::assertSame($content, $documents[0], 'The content type of the same name keeps its field as it was.');
    }

    public function testTheJobMovesAStepsDataInItsKindsPlacesOnly(): void
    {
        $head = $this->apply([$this->event('venue')], null);
        $item = $this->item(['venue' => 'Hall']);
        // A form's rename, as forms would record it
        $this->connection->executeStatement('UPDATE quire.schema_revision SET steps = CAST(? AS jsonb) WHERE id = ?', [json_encode([['action' => 'rename', 'kind' => 'form', 'document' => 'event', 'field' => $this->uuid(9), 'from' => ['venue'], 'to' => 'place', 'phase' => 'data', 'changed' => 0]]), $head]);
        /** @var \ArrayObject<int, string> $calls */
        $calls = new \ArrayObject();
        $forms = new readonly class($calls) implements SchemaDataParticipantInterface {
            /** @param \ArrayObject<int, string> $calls */
            public function __construct(private \ArrayObject $calls)
            {
            }

            public function count(string $kind, string $document, array $names): int
            {
                return 0;
            }

            public function rename(string $kind, string $document, array $from, string $to, int $limit): int
            {
                $this->calls->append(\sprintf('%s %s %s→%s', $kind, $document, implode(',', $from), $to));

                return 0;
            }

            public function purge(string $kind, string $document, array $names, int $limit): int
            {
                return 0;
            }
        };

        $this->runner([$forms, new ContentFieldsParticipant($this->connection)])->run(static fn (): null => null);

        self::assertSame(['form event venue→place'], $calls->getArrayCopy());
        self::assertSame('{"venue": "Hall"}', $this->connection->fetchOne('SELECT fields::text FROM quire.content WHERE id = ?', [$item]), 'The content type\'s values stay.');
    }

    /**
     * @param list<mixed> $documents
     */
    private function apply(array $documents, ?string $base): string
    {
        return $this->revisions->apply($documents, $base, null, null, static fn (): null => null);
    }

    /**
     * @param list<SchemaDataParticipantInterface>|null $participants
     */
    private function runner(?array $participants = null, int $batch = SchemaStepRunner::BATCH): SchemaStepRunner
    {
        return new SchemaStepRunner($this->connection, $this->revisions, $participants ?? [new ContentFieldsParticipant($this->connection)], new NullLogger(), $batch);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function item(array $fields): string
    {
        $id = $this->connection->fetchOne(
            "INSERT INTO quire.content (type, status, locale, title, slug, path, body_format, fields, created_at, updated_at) VALUES ('event', 'draft', 'en', 'Event', ?, ?, 'markdown', CAST(? AS jsonb), now(), now()) RETURNING id",
            [$slug = 'event-'.bin2hex(random_bytes(4)), '/'.$slug, json_encode((object) $fields)],
        );
        \assert(\is_string($id));

        return $id;
    }

    /**
     * @return array<mixed>
     */
    private function fields(string $id): array
    {
        $fields = $this->json('SELECT fields FROM quire.content WHERE id = ?', $id);

        return \is_array($fields) ? $fields : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function steps(string $revision): array
    {
        $steps = $this->json('SELECT steps FROM quire.schema_revision WHERE id = ?', $revision);
        \assert(\is_array($steps) && array_is_list($steps));
        /** @var list<array<string, mixed>> $list */
        $list = $steps;

        return $list;
    }

    /**
     * The JSON column the query selects, decoded.
     */
    private function json(string $sql, string $id): mixed
    {
        $json = $this->connection->fetchOne($sql, [$id]);
        \assert(\is_string($json));

        return json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * The event type's first field as the revision stored it, or [] when it has none.
     *
     * @return array<mixed>
     */
    private function field(string $revision): array
    {
        $documents = $this->json('SELECT documents FROM quire.schema_revision WHERE id = ?', $revision);
        $document = \is_array($documents) ? $documents[0] ?? null : null;
        $field = \is_array($document) && \is_array($document['fields'] ?? null) ? $document['fields'][0] ?? [] : [];

        return \is_array($field) && $this->uuid(2) === ($field['id'] ?? null) ? $field : [];
    }

    /**
     * The event type, with its first field under the name given.
     *
     * @param list<string> $formerly
     *
     * @return array<string, mixed>
     */
    private function event(string $name, array $formerly = [], string $label = 'Venue', bool $retired = false): array
    {
        $field = ['id' => $this->uuid(2), 'name' => $name, 'type' => 'string', 'label' => $label, 'help' => null, 'required' => false, 'options' => []];

        if ([] !== $formerly) {
            $field['formerly'] = $formerly;
        }

        if ($retired) {
            $field['retired'] = true;
        }

        return ['quire-schema' => 1, 'kind' => 'content-type', 'id' => $this->uuid(1), 'name' => 'event', 'label' => 'Event', 'plural' => 'Events', 'fields' => [
            $field,
            ['id' => $this->uuid(3), 'name' => 'seats', 'type' => 'int', 'label' => 'Seats', 'help' => null, 'required' => false, 'options' => []],
        ]];
    }

    private function uuid(int $n): string
    {
        return \sprintf('00000000-0000-4000-8000-%012d', $n);
    }
}
