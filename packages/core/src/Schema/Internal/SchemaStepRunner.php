<?php

declare(strict_types=1);

namespace Quire\Schema\Internal;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Quire\Extension\Rebuild\RebuildFailedException;
use Quire\Schema\SchemaDataParticipantInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Runs the open data steps of schema changes: every participant moves (or removes) the data in batches
 * until none is left, the progress is recorded after each batch, and then the revision that finishes the
 * steps is recorded (see {@see SchemaRevisions::contract()}).
 *
 * Batches are idempotent, so a run stopped at any point (a worker killed, a backup restored) picks up
 * where it was on the next run, without losing or doubling a value. One run at a time: a run that finds
 * another one going leaves the work to it.
 *
 * @internal
 */
final readonly class SchemaStepRunner
{
    public const int BATCH = 500;

    /** Lock key for runs: a session lock, so it's held across the batches' transactions */
    private const int LOCK = 0x5143_5354;

    /**
     * @param iterable<SchemaDataParticipantInterface> $participants
     */
    public function __construct(
        private Connection $connection,
        private SchemaRevisions $revisions,
        #[AutowireIterator(SchemaDataParticipantInterface::TAG)]
        private iterable $participants,
        private LoggerInterface $logger,
        private int $batch = self::BATCH,
    ) {
    }

    /**
     * @param \Closure(string): void $output Receives the rebuild's progress
     *
     * @return bool False when another run is going
     */
    public function run(\Closure $output): bool
    {
        if (true !== $this->connection->fetchOne('SELECT pg_try_advisory_lock(?)', [self::LOCK])) {
            return false;
        }

        try {
            foreach ($this->revisions->openSteps() as $revision => $steps) {
                foreach ($steps as $index => $step) {
                    if ('data' === $step['phase']) {
                        $this->moveData($revision, $index, $step);
                    }
                }

                try {
                    $this->revisions->contract($revision, $output);
                } catch (RebuildFailedException $e) {
                    // Tried again on the next run; the site report warns about a step open for a day
                    $this->logger->error('A schema change\'s data has moved, but the build that finishes it failed: {message}', ['message' => $e->getMessage(), 'revision' => $revision]);
                }
            }
        } finally {
            $this->connection->executeStatement('SELECT pg_advisory_unlock(?)', [self::LOCK]);
        }

        return true;
    }

    /**
     * @param array{action: string, kind: string, document: string, field: string, from: list<string>, to: ?string, phase: string, changed: int} $step
     */
    private function moveData(string $revision, int $index, array $step): void
    {
        $changed = $step['changed'];
        $kind = $step['kind'];

        foreach ($this->participants as $participant) {
            do {
                $moved = SchemaSteps::RENAME === $step['action']
                    ? $participant->rename($kind, $step['document'], $step['from'], (string) $step['to'], $this->batch)
                    : $participant->purge($kind, $step['document'], $step['from'], $this->batch);

                if ($moved > 0) {
                    $changed += $moved;
                    $this->revisions->progress($revision, $index, $changed, 'data');
                }
            } while ($moved > 0);
        }

        foreach ($this->participants as $participant) {
            if ($participant->count($kind, $step['document'], $step['from']) > 0) {
                // Written back under an old name meanwhile: left for the next run
                return;
            }
        }

        $this->revisions->progress($revision, $index, $changed, 'contract');
    }
}
