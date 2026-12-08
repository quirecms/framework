<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Quire\Clock\Instant;
use Quire\Mail\Mailer;
use Quire\Runtime\SiteWarningsInterface;

/**
 * Issues go only through the bulk transport: the site report says when there is none, and when the
 * provider's webhook, which reports bounces and complaints, is missing or quiet while issues are sent.
 *
 * @internal
 */
final readonly class NewsletterWarnings implements SiteWarningsInterface
{
    /** Issues sent this long without word from the provider's webhook are worth a warning */
    public const int QUIET_DAYS = 30;

    public function __construct(
        private Mailer $mailer,
        private Webhook $webhook,
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    public function warnings(): array
    {
        if (!$this->mailer->sendsBulk()) {
            return ['The newsletter can\'t send issues: the site has no bulk email transport. Set MAILER_BULK_DSN (on Postmark, its broadcast stream).'];
        }

        $since = $this->clock->now()->modify(\sprintf('-%d days', self::QUIET_DAYS));
        $sent = false !== $this->connection->fetchOne('SELECT 1 FROM quire.newsletter_issue WHERE sending_at >= ? LIMIT 1', [$since->format(Instant::SQL)]);
        $status = $this->webhook->status(Webhook::POSTMARK);

        if (!$sent) {
            return [];
        }

        if (null === $status) {
            return ['The newsletter hears of no bounces or spam complaints: its webhook isn\'t set up. Run "quire:newsletter:webhook".'];
        }

        $last = $status['last_event_at'] ?? $status['created_at'];

        return Instant::parse($last) < $since ? [\sprintf('The newsletter heard nothing from its webhook in %d days while it sent issues. Check the webhook in Postmark.', self::QUIET_DAYS)] : [];
    }
}
