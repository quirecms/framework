<?php

declare(strict_types=1);

namespace Quire\Schema\Internal;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Quire\Audit\AuditLog;
use Quire\Clock\Instant;
use Quire\Extend\ExtenderException;
use Quire\Extension\Boot\CompileTimeState;
use Quire\Extension\Boot\OfflineBoot;
use Quire\Extension\Rebuild\AppRebuilderInterface;
use Quire\Extension\Rebuild\RebuildFailedException;
use Quire\Extension\State\ExtensionStateStoreInterface;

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
 * @internal
 */
final readonly class SchemaRevisions
{
    public const string AUDIT_ACTION = 'schema.apply';

    /** Lock key for applies, so two never run at once */
    private const int LOCK = 0x5143_5348;

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private OfflineBoot $offline,
        private ExtensionStateStoreInterface $extensions,
        private AppRebuilderInterface $rebuilder,
        private AuditLog $audit,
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
        $problems = AdminLayer::problems($documents);

        if ([] !== $problems) {
            throw new SchemaChangeRefusedException($problems);
        }

        try {
            $built = $this->offline->boot($this->extensions->enabledIds(), $documents);
        } catch (ExtenderException $e) {
            throw new SchemaChangeRefusedException([$e->getMessage()], $e);
        }

        /** @var list<string> $left */
        $left = $built->getParameterBag()->all()[AdminLayer::PROBLEMS_PARAMETER] ?? [];

        if ([] !== $left) {
            throw new SchemaChangeRefusedException($left);
        }

        $id = $this->connection->transactional(function () use ($documents, $base, $authorId, $note): string {
            $this->connection->executeStatement('SELECT pg_advisory_xact_lock(?)', [self::LOCK]);
            [$head] = $this->head();

            if ($head !== $base) {
                throw new SchemaChangeRefusedException(['The schema was changed since this change was started. Start again from the current schema.']);
            }

            $id = $this->connection->fetchOne(
                'INSERT INTO quire.schema_revision (base_id, author_id, status, documents, steps, note, created_at) VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id',
                [$base, $authorId, 'applying', json_encode($documents, \JSON_THROW_ON_ERROR), '[]', $note, $this->clock->now()->format(Instant::SQL)],
            );
            \assert(\is_string($id));
            $this->moveHead($id);

            return $id;
        });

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

        $this->connection->executeStatement('UPDATE quire.schema_revision SET status = ?, applied_at = ? WHERE id = ?', ['applied', $this->clock->now()->format(Instant::SQL), $id]);
        $this->audit->record(self::AUDIT_ACTION, 'schema_revision', $id, $note, ['base' => $base, 'documents' => \count($documents)], actorId: $authorId);

        return $id;
    }

    private function moveHead(string $revision): void
    {
        $this->connection->executeStatement('INSERT INTO quire.schema_head (singleton, revision_id) VALUES (TRUE, ?) ON CONFLICT (singleton) DO UPDATE SET revision_id = EXCLUDED.revision_id', [$revision]);
    }
}
