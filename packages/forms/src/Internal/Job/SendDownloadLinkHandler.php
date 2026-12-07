<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Job;

use Psr\Log\LoggerInterface;
use Quire\Clock\Instant;
use Quire\Forms\FormsSettings;
use Quire\Forms\Internal\Delivery\DeliveryTarget;
use Quire\Forms\Internal\Delivery\DeliveryTargets;
use Quire\Forms\Internal\Delivery\Links;
use Quire\Forms\Internal\Http\DownloadController;
use Quire\Forms\Internal\Submissions;
use Quire\Mail\Mail;
use Quire\Mail\Mailer;
use Quire\Mail\MailNotConfiguredException;
use Quire\Settings\Settings;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Arms the link with a new secret and mails it to the submission's address: the file's title, the link,
 * how long it works. Nothing the visitor typed, no images from elsewhere, nothing that tracks.
 *
 * @internal
 */
#[AsMessageHandler]
final readonly class SendDownloadLinkHandler
{
    public function __construct(
        private Links $links,
        private Submissions $submissions,
        private DeliveryTargets $targets,
        private Mailer $mailer,
        private Settings $settings,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SendDownloadLink $job): void
    {
        $link = $this->links->get($job->linkId);
        $submission = null === $link ? null : $this->submissions->find($link['submission_id']);

        if (null === $link || null === $submission || null === $link['subject_email']) {
            return; // erased meanwhile
        }

        $target = $this->targets->find($link['content_id'], $link['field']);

        if (!$target instanceof DeliveryTarget) {
            $this->logger->info('A download link wasn\'t mailed: its file is no longer available.', ['link' => $link['id']]);

            return;
        }

        $token = $this->links->arm($link['id']);

        if (null === $token) {
            return;
        }

        $mail = Mail::to($link['subject_email'])
            ->template('@quire_forms/email/download')
            ->subject('Your download: {title}', ['title' => $target->title], 'quire-forms')
            ->context([
                'title' => $target->title,
                'url' => $this->mailer->link(DownloadController::ROUTE, ['token' => $token]),
                'expires_at' => Instant::parse($link['expires_at']),
                'uses' => $link['max_uses'],
                'sent_at' => Instant::parse($link['created_at']),
            ]);
        $replyTo = $this->replyTo($submission['definition']);

        if (null !== $replyTo) {
            $mail = $mail->replyTo($replyTo);
        }

        try {
            $this->mailer->send($mail);
        } catch (MailNotConfiguredException) {
            $this->logger->warning('A download link wasn\'t mailed: the site sends no emails.', ['link' => $link['id']]);
        }
    }

    /**
     * Where a reply goes: the form's first address, else the setting's; never an admin's own address.
     *
     * @param array<string, mixed> $form
     */
    private function replyTo(array $form): ?string
    {
        $own = \is_array($form['notify'] ?? null) ? array_values(array_filter($form['notify'], \is_string(...))) : [];
        $parts = preg_split('/[\s,;]+/', $this->settings->getString(FormsSettings::NOTIFY_TO), flags: \PREG_SPLIT_NO_EMPTY);
        $listed = array_values(array_filter(false === $parts ? [] : $parts, static fn (string $address): bool => false !== filter_var($address, \FILTER_VALIDATE_EMAIL)));

        return $own[0] ?? $listed[0] ?? null;
    }
}
