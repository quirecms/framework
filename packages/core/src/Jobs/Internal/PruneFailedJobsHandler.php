<?php

declare(strict_types=1);

namespace Quire\Jobs\Internal;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Quire\Jobs\PruneFailedJobs;
use Quire\Settings\Settings;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @internal
 */
#[AsMessageHandler]
final readonly class PruneFailedJobsHandler
{
    public function __construct(
        private Connection $connection,
        private Settings $settings,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(PruneFailedJobs $job): void
    {
        $days = max(1, $this->settings->getInt(PruneFailedJobs::RETENTION_SETTING));

        // The transport writes UTC times without a zone (see JobStatus); created_at is when the job
        // failed for good, since it's then moved to the failed queue as a new row.
        $this->connection->executeStatement(
            "DELETE FROM quire.job WHERE queue_name = 'failed' AND created_at < CAST(? AS timestamp)",
            [$this->clock->now()->modify(\sprintf('-%d days', $days))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        );
    }
}
