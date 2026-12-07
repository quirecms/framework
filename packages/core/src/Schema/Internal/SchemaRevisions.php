<?php

declare(strict_types=1);

namespace Quire\Schema\Internal;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Quire\Audit\AuditLog;
use Quire\Clock\Instant;
use Quire\Extend\ExtenderException;
use Quire\Extend\SchemaKinds;
use Quire\Extension\Boot\CompileTimeState;
use Quire\Extension\Boot\OfflineBoot;
use Quire\Extension\Rebuild\AppRebuilderInterface;
use Quire\Extension\Rebuild\RebuildFailedException;
use Quire\Extension\State\ExtensionStateStoreInterface;
use Quire\Schema\Job\ApplySchemaSteps;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The admin's schema as revisions: the applied one (the head), and applying a new one.
 *
 * An apply runs in this order, so the site never serves a build that doesn't match its data:
 * 1. the new documents are checked as untrusted input and built in a container of their own: a schema
 *    that wouldn't build is refused before anything is written;
 * 2. the revision is recorded as applying and becomes the head, both only if the head is still the one
 *    the change was made on;
 * 3. the application is rebuilt with it and the workers restarted;
 * 4. the revision is marked applied. If the rebuild fails, the head goes back, the revision is marked
 *    failed, and the application is rebuilt as it was.
 *
 * A change that renames fields, and a purge, open data steps (see {@see SchemaSteps}): the background job
 * moves the data, then {@see contract()} records the revision that finishes them. While a step is open,
 * the only change applied is one that undoes it.
 *
 * @phpstan-import-type Step from SchemaSteps
 *
 * @internal
 */
final readonly class SchemaRevisions
{
    public const string AUDIT_ACTION = 'schema.apply';

    public const string PURGE_AUDIT_ACTION = 'schema.purge';

    /** Lock key for applies, so two never run at once */
    private const int LOCK = 0x5143_5348;

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private OfflineBoot $offline,
        private ExtensionStateStoreInterface $extensions,
        private AppRebuilderInterface $rebuilder,
        private AuditLog $audit,
        private MessageBusInterface $bus,
        // The registered kinds, as SchemaKinds::instances() reads them
        #[Autowire(param: SchemaKinds::PARAMETER)]
        private mixed $kinds = [],
    ) {
    }

    /**
     * @return array{?string, list<mixed>} The applied revision's ID (null when none) and its documents
     */
    public function head(): array
    {
        return CompileTimeState::schemaHeadIn($this->connection);
    }

    /**
     * Applies documents as the admin's new schema.
     *
     * @param list<mixed>            $documents The admin's whole schema after the change
     * @param string|null            $base      The head the change was made on (null: there was none)
     * @param \Closure(string): void $output    Receives the rebuild's progress
     *
     * @return string The new revision's ID
     *
     * @throws SchemaChangeRefusedException when the change can't be applied; nothing was changed
     * @throws RebuildFailedException       when the rebuild failed; the site is back on the previous head
     */
    public function apply(array $documents, ?string $base, ?string $authorId, ?string $note, \Closure $output): string
    {
        $problems = AdminLayer::problems($documents, SchemaKinds::instances($this->kinds));

        if ([] !== $problems) {
            throw new SchemaChangeRefusedException($problems);
        }

        // Steps against the head the change was made on: the head is checked to still be it, under the lock
        [$head, $headDocuments] = $this->head();
        [$documents, $steps] = null === $head || $head !== $base ? [$documents, []] : SchemaSteps::derive($headDocuments, $documents);

        try {
            $built = $this->offline->boot($this->extensions->enabledIds(), $documents);
        } catch (ExtenderException $e) {
            throw new SchemaChangeRefusedException([$e->getMessage()], $e);
        }

        // A document this change adds or changes must build. One it leaves as it was may stay left out, e.g.
        // a form while the forms extension is disabled: its data is kept for when it's back.
        /** @var array<string, string> $left */
        $left = $built->getParameterBag()->all()[AdminLayer::LEFT_OUT_PARAMETER] ?? [];
        $kept = array_column(array_filter($headDocuments, \is_array(...)), null, 'id');
        $refused = array_filter($left, static function (string $message, string $id) use ($documents, $kept): bool {
            foreach ($documents as $document) {
                if (\is_array($document) && ($document['id'] ?? null) === $id) {
                    return SchemaSteps::canonical($document) !== SchemaSteps::canonical($kept[$id] ?? null);
                }
            }

            return true;
        }, \ARRAY_FILTER_USE_BOTH);

        if ([] !== $refused) {
            throw new SchemaChangeRefusedException(array_values($refused));
        }

        $id = $this->connection->transactional(function () use ($documents, $headDocuments, $steps, $base, $authorId, $note): string {
            $this->connection->executeStatement('SELECT pg_advisory_xact_lock(?)', [self::LOCK]);
            [$head] = $this->head();

            if ($head !== $base) {
                throw new SchemaChangeRefusedException(['The schema was changed since this change was started. Start again from the current schema.']);
            }

            $open = $this->openSteps();

            if ([] !== $open) {
                if (!SchemaSteps::undoes($headDocuments, $documents, array_merge(...array_values($open)))) {
                    throw new SchemaChangeRefusedException(['Data is still moving for an earlier change to the schema. Wait until it has finished, or undo that change first.']);
                }

                foreach (array_keys($open) as $revision) {
                    $this->setPhases($revision, ['data', 'contract'], 'cancelled');
                }
            }

            return $this->record($base, $authorId, $documents, $steps, $note);
        });

        $this->rebuildOrGoBack($id, $base, $output);
        $this->connection->executeStatement('UPDATE quire.schema_revision SET status = ?, applied_at = ? WHERE id = ?', ['applied', $this->clock->now()->format(Instant::SQL), $id]);
        $this->audit->record(self::AUDIT_ACTION, 'schema_revision', $id, $note, ['base' => $base, 'documents' => \count($documents), 'steps' => \count($steps)], actorId: $authorId);

        if ([] !== $steps) {
            $this->bus->dispatch(new ApplySchemaSteps());
        }

        return $id;
    }

    /**
     * Removes a retired field's values, kept revisions and pending changes included, and then the field.
     *
     * Records a revision that opens a purge step; the background job removes the values, and then records
     * the revision without the field.
     *
     * @param string                 $kind     The document's kind, e.g. "content-type"
     * @param string                 $document The document's name
     * @param string                 $field    The field's ID
     * @param \Closure(string): void $output   Receives the rebuild's progress
     *
     * @return string The new revision's ID
     *
     * @throws SchemaChangeRefusedException when the field isn't a retired one of the head, or data is still moving
     * @throws RebuildFailedException       when the rebuild failed; the site is back on the previous head
     */
    public function purge(string $kind, string $document, string $field, string $base, ?string $authorId, ?string $note, \Closure $output): string
    {
        $id = $this->connection->transactional(function () use ($kind, $document, $field, $base, $authorId, $note): string {
            $this->connection->executeStatement('SELECT pg_advisory_xact_lock(?)', [self::LOCK]);
            [$head, $documents] = $this->head();

            if ($head !== $base) {
                throw new SchemaChangeRefusedException(['The schema was changed since this change was started. Start again from the current schema.']);
            }

            if ([] !== $this->openSteps()) {
                throw new SchemaChangeRefusedException(['Data is still moving for an earlier change to the schema. Wait until it has finished.']);
            }

            $found = SchemaSteps::fieldsById($documents)[$kind][$document][$field] ?? null;

            if (null === $found || !$found['retired']) {
                throw new SchemaChangeRefusedException(['Only a field retired in the applied schema can have its values removed. Retire it first.']);
            }

            $step = ['action' => SchemaSteps::PURGE, 'kind' => $kind, 'document' => $document, 'field' => $field, 'from' => [$found['name'], ...$found['formerly']], 'to' => null, 'phase' => 'data', 'changed' => 0];

            return $this->record($base, $authorId, $documents, [$step], $note);
        });

        $this->rebuildOrGoBack($id, $base, $output);
        $this->connection->executeStatement('UPDATE quire.schema_revision SET status = ?, applied_at = ? WHERE id = ?', ['applied', $this->clock->now()->format(Instant::SQL), $id]);
        $this->audit->record(self::PURGE_AUDIT_ACTION, 'schema_revision', $id, $note, ['base' => $base, 'kind' => $kind, 'document' => $document, 'field' => $field], actorId: $authorId);
        $this->bus->dispatch(new ApplySchemaSteps());

        return $id;
    }

    /**
     * Once a revision's steps have moved their data: records the revision that finishes them (renamed
     * fields without their former names, purged fields gone) and rebuilds with it. If the rebuild fails,
     * the head goes back to the revision, whose build reads the data under every name, and the steps stay
     * in the contract phase, to be tried again.
     *
     * @param \Closure(string): void $output
     *
     * @throws RebuildFailedException
     */
    public function contract(string $revision, \Closure $output): void
    {
        $id = $this->connection->transactional(function () use ($revision): ?string {
            $this->connection->executeStatement('SELECT pg_advisory_xact_lock(?)', [self::LOCK]);
            [$head, $documents] = $this->head();
            $steps = $this->openSteps()[$revision] ?? [];

            if ($head !== $revision || [] === $steps || [] !== array_filter($steps, static fn (array $step): bool => 'contract' !== $step['phase'])) {
                return null;
            }

            return $this->record($revision, null, SchemaSteps::contracted($documents, array_values($steps)), [], 'Finished moving data');
        });

        if (null === $id) {
            return;
        }

        $this->rebuildOrGoBack($id, $revision, $output);
        $this->connection->transactional(function () use ($id, $revision): void {
            $this->connection->executeStatement('UPDATE quire.schema_revision SET status = ?, applied_at = ? WHERE id = ?', ['applied', $this->clock->now()->format(Instant::SQL), $id]);
            $this->setPhases($revision, ['contract'], 'done');
        });
    }

    /**
     * The steps not finished yet, by the applied revision that opened them, oldest first, each under its
     * index in the revision's steps.
     *
     * @return array<string, non-empty-array<int, Step>>
     */
    public function openSteps(): array
    {
        /** @var list<array{id: string, steps: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, steps FROM quire.schema_revision WHERE status = 'applied' AND jsonb_path_exists(steps, '\$[*] ? (@.phase == \"data\" || @.phase == \"contract\")') ORDER BY created_at, id",
        );
        $open = [];

        foreach ($rows as $row) {
            /** @var list<Step> $steps */
            $steps = json_decode($row['steps'], true, flags: \JSON_THROW_ON_ERROR);
            $unfinished = array_filter($steps, static fn (array $step): bool => \in_array($step['phase'], SchemaSteps::OPEN, true));

            if ([] !== $unfinished) {
                $open[$row['id']] = $unfinished;
            }
        }

        return $open;
    }

    /**
     * Records a step's progress: how many rows it changed, and its phase.
     */
    public function progress(string $revision, int $index, int $changed, string $phase): void
    {
        $this->connection->executeStatement(
            'UPDATE quire.schema_revision SET steps = jsonb_set(jsonb_set(steps, CAST(? AS text[]), to_jsonb(CAST(? AS int))), CAST(? AS text[]), to_jsonb(CAST(? AS text))) WHERE id = ?',
            ['{'.$index.',changed}', $changed, '{'.$index.',phase}', $phase, $revision],
        );
    }

    /**
     * @param list<mixed> $documents
     * @param list<Step>  $steps
     */
    private function record(?string $base, ?string $authorId, array $documents, array $steps, ?string $note): string
    {
        $id = $this->connection->fetchOne(
            'INSERT INTO quire.schema_revision (base_id, author_id, status, documents, steps, note, created_at) VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [$base, $authorId, 'applying', json_encode($documents, \JSON_THROW_ON_ERROR), json_encode($steps, \JSON_THROW_ON_ERROR), $note, $this->clock->now()->format(Instant::SQL)],
        );
        \assert(\is_string($id));
        $this->moveHead($id);

        return $id;
    }

    /**
     * @param \Closure(string): void $output
     *
     * @throws RebuildFailedException after putting the head back on $base and rebuilding with it
     */
    private function rebuildOrGoBack(string $id, ?string $base, \Closure $output): void
    {
        try {
            $this->rebuilder->rebuild(false, $output);
        } catch (RebuildFailedException $e) {
            $this->connection->transactional(function () use ($id, $base): void {
                $this->connection->executeStatement('UPDATE quire.schema_revision SET status = ? WHERE id = ?', ['failed', $id]);
                null === $base ? $this->connection->executeStatement('DELETE FROM quire.schema_head') : $this->moveHead($base);
            });
            $this->rebuilder->rebuild(false, $output);

            throw $e;
        }
    }

    /**
     * @param list<string> $from
     */
    private function setPhases(string $revision, array $from, string $to): void
    {
        $this->connection->executeStatement(
            "UPDATE quire.schema_revision SET steps = (
                SELECT coalesce(jsonb_agg(CASE WHEN step ->> 'phase' = ANY(CAST(? AS text[])) THEN jsonb_set(step, '{phase}', to_jsonb(CAST(? AS text))) ELSE step END ORDER BY n), '[]')
                FROM jsonb_array_elements(steps) WITH ORDINALITY AS s(step, n)
            ) WHERE id = ?",
            ['{'.implode(',', $from).'}', $to, $revision],
        );
    }

    private function moveHead(string $revision): void
    {
        $this->connection->executeStatement('INSERT INTO quire.schema_head (singleton, revision_id) VALUES (TRUE, ?) ON CONFLICT (singleton) DO UPDATE SET revision_id = EXCLUDED.revision_id', [$revision]);
    }
}
