<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal\Job;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Quire\Clock\Instant;
use Quire\Mail\Mailer;
use Quire\Mail\MailNotConfiguredException;
use Quire\Newsletter\Internal\Deliveries;
use Quire\Newsletter\Internal\IssueMail;
use Quire\Newsletter\Internal\Issues;
use Quire\Newsletter\NewsletterSettings;
use Quire\Settings\Settings;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Sends a batch of an issue, each mail with its own unsubscribe link, marking each sent as soon as the
 * transport takes it. A worker that dies leaves its batch to be taken again: nothing is lost, and a mail
 * may go twice.
 *
 * @internal
 */
#[AsMessageHandler]
final readonly class SendIssueHandler
{
    public function __construct(
        private Issues $issues,
        private Deliveries $deliveries,
        private IssueMail $mails,
        private Mailer $mailer,
        private Settings $settings,
        private Connection $connection,
        private ClockInterface $clock,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SendIssue $job): void
    {
        $issue = $this->issues->get($job->issueId);

        if (null === $issue || 'sending' !== $issue['status']) {
            return;
        }

        $batch = max(1, min(1000, $this->settings->getInt(NewsletterSettings::PER_MINUTE)));

        foreach ($this->deliveries->claim($issue['id'], $batch) as $delivery) {
            $mail = $this->mails->mail($issue, $delivery['email'], $this->deliveries->unsubscribeToken($delivery['id']), $delivery['confirmed_at']);

            try {
                $this->mailer->send($mail);
            } catch (MailNotConfiguredException) {
                // Left to be sent once it's set; the admin and the site report say so
                $this->logger->error('An issue of the newsletter stopped: the site has no bulk email transport. Set MAILER_BULK_DSN.', ['issue' => $issue['id']]);

                return;
            }

            $this->deliveries->sent($delivery['id']);
        }

        if (0 === $this->deliveries->left($issue['id'])) {
            $this->connection->executeStatement("UPDATE quire.newsletter_issue SET status = 'sent', sent_at = ? WHERE id = ? AND status = 'sending'", [$this->clock->now()->format(Instant::SQL), $issue['id']]);

            return;
        }

        $this->bus->dispatch(new SendIssue($issue['id']), [new DelayStamp(60_000)]);
    }
}
