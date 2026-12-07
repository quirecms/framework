<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Job;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Quire\Clock\Instant;
use Quire\Forms\Internal\Delivery\Links;
use Quire\Forms\Internal\Retention;
use Quire\Forms\Job\PruneSubmissions;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Removes each submitted value once its field's time is over, counted from when it was sent (see
 * {@see Retention}): the subject's address with the subject's field, and a submission once it holds no
 * value. Every version is pruned by its own fields, so a field the form no longer has is pruned too.
 * Versions are kept: they hold the form's labels and purposes, nothing a visitor sent.
 *
 * @internal
 */
#[AsMessageHandler]
final readonly class PruneSubmissionsHandler
{
    public function __construct(
        private Connection $connection,
        private Retention $retention,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private Links $links,
    ) {
    }

    public function __invoke(PruneSubmissions $job): void
    {
        $now = $this->clock->now();
        $values = 0;
        $deleted = 0;

        /** @var list<array{id: string, definition: string}> $versions */
        $versions = $this->connection->fetchAllAssociative('SELECT id, definition FROM quire.forms_version');

        foreach ($versions as $version) {
            $definition = json_decode($version['definition'], true, flags: \JSON_THROW_ON_ERROR);

            if (!\is_array($definition)) {
                continue;
            }

            /** @var array<string, mixed> $definition */
            $days = $this->retention->days($definition);
            $subjects = array_column(array_filter(Retention::fields($definition), static fn (array $field): bool => true === ($field['subject'] ?? false)), 'id');

            foreach ($days as $field => $keep) {
                $values += (int) $this->connection->executeStatement(
                    'UPDATE quire.forms_submission SET "values" = "values" - CAST(? AS text), subject_email = CASE WHEN ? THEN NULL ELSE subject_email END
                     WHERE version_id = ? AND created_at < ? AND (jsonb_exists("values", ?) OR (? AND subject_email IS NOT NULL))',
                    [$field, \in_array($field, $subjects, true), $version['id'], $now->modify(\sprintf('-%d days', $keep))->format(Instant::SQL), $field, \in_array($field, $subjects, true)],
                    [1 => ParameterType::BOOLEAN, 5 => ParameterType::BOOLEAN],
                );
            }

            // Sent with nothing in its optional fields, or with all its values gone: kept no longer than its shortest field
            $deleted += (int) $this->connection->executeStatement(
                'DELETE FROM quire.forms_submission WHERE version_id = ? AND "values" = \'{}\'::jsonb AND created_at < ?',
                [$version['id'], $now->modify(\sprintf('-%d days', [] === $days ? 0 : min($days)))->format(Instant::SQL)],
            );
        }

        // Download links that ended a month ago and were followed by a newer one
        $links = $this->links->prune();

        if ($links > 0) {
            $this->logger->info('Removed {links} download links that a newer link replaced.', ['links' => $links]);
        }

        if ($values + $deleted > 0) {
            $this->logger->info('Removed {values} values of form submissions kept as long as their fields say, and {deleted} submissions left with none.', ['values' => $values, 'deleted' => $deleted]);
        }
    }
}
