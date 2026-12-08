<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal\Job;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Quire\Mail\Mail;
use Quire\Mail\Mailer;
use Quire\Mail\MailNotConfiguredException;
use Quire\Newsletter\Internal\Http\ConfirmController;
use Quire\Newsletter\Internal\Subscribers;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Mails the confirm link, through the site's own (transactional) mail: it's a reply to what the visitor
 * did, not a newsletter.
 *
 * @internal
 */
#[AsMessageHandler]
final readonly class SendConfirmationHandler
{
    public function __construct(
        private Subscribers $subscribers,
        private Mailer $mailer,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SendConfirmation $job): void
    {
        $subscriber = $this->subscribers->get($job->subscriberId);
        $token = null === $subscriber ? null : $this->subscribers->link($subscriber['id']);

        if (null === $subscriber || null === $token) {
            return; // confirmed, unsubscribed or erased meanwhile
        }

        $now = $this->clock->now();
        $mail = Mail::to($subscriber['email'])
            ->template('@quire_newsletter/email/confirm')
            ->subject('Confirm your subscription to the newsletter', [], 'quire-newsletter')
            ->context([
                'url' => $this->mailer->link(ConfirmController::ROUTE, ['token' => $token]),
                'expires_at' => $now->modify(\sprintf('+%d days', Subscribers::CONFIRM_DAYS)),
                'sent_at' => $now,
                'keep_days' => Subscribers::KEEP_DAYS,
            ]);

        try {
            $this->mailer->send($mail);
        } catch (MailNotConfiguredException) {
            $this->logger->warning('A newsletter confirm link wasn\'t mailed: the site sends no emails.', ['subscriber' => $subscriber['id']]);
        }
    }
}
