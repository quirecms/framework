<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal\Job;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Quire\Clock\Instant;
use Quire\Newsletter\Internal\Subscribers;
use Quire\Newsletter\Job\PruneSubscribers;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @internal
 */
#[AsMessageHandler]
final readonly class PruneSubscribersHandler
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(PruneSubscribers $job): void
    {
        $before = $this->clock->now()->modify(\sprintf('-%d days', Subscribers::KEEP_DAYS))->format(Instant::SQL);

        // Subscribed addresses stay while they're subscribed
        $pending = (int) $this->connection->executeStatement("DELETE FROM quire.newsletter_subscriber WHERE status = 'pending' AND coalesce(last_link_at, created_at) < ?", [$before]);
        $unsubscribed = (int) $this->connection->executeStatement("DELETE FROM quire.newsletter_subscriber WHERE status = 'unsubscribed' AND unsubscribed_at < ?", [$before]);
        $this->connection->executeStatement('DELETE FROM quire.newsletter_confirmation WHERE expires_at < ?', [$before]);

        if ($pending + $unsubscribed > 0) {
            $this->logger->info('The newsletter deleted {pending} addresses never confirmed and {unsubscribed} unsubscribed.', ['pending' => $pending, 'unsubscribed' => $unsubscribed]);
        }
    }
}
