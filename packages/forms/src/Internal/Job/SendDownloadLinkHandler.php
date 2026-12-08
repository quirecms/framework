<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Job;

use Psr\Log\LoggerInterface;
use Quire\Clock\Instant;
use Quire\Forms\Internal\Delivery\DeliveryTarget;
use Quire\Forms\Internal\Delivery\DeliveryTargets;
use Quire\Forms\Internal\Delivery\Links;
use Quire\Forms\Internal\Delivery\ReplyTo;
use Quire\Forms\Internal\Http\DownloadController;
use Quire\Forms\Internal\OptInActions;
use Quire\Forms\Internal\Submissions;
use Quire\Forms\MailBlock;
use Quire\Mail\Mail;
use Quire\Mail\Mailer;
use Quire\Mail\MailNotConfiguredException;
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
        private ReplyTo $replyTo,
        private OptInActions $actions,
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

        // Its footer says to reply to be removed: never sent where a reply can't go
        $notify = $submission['definition']['notify'] ?? [];
        $replyTo = $this->replyTo->address(\is_array($notify) ? array_values(array_filter($notify, \is_string(...))) : []);

        if (null === $replyTo) {
            $this->logger->warning('A download link wasn\'t mailed: replies to it would have nowhere to go. Set "Send submissions to".', ['link' => $link['id']]);

            return;
        }

        $token = $this->links->arm($link['id']);

        if (null === $token) {
            return;
        }

        // What the visitor opted into, e.g. the newsletter's confirm button: never at the cost of this mail
        $blocks = [];
        $version = $this->submissions->versionOf($submission['id']);

        foreach (null === $version ? [] : OptInActions::ticked($submission, $version, true) as ['action' => $action, 'optIn' => $optIn]) {
            $block = $this->actions->mailBlock($action, $optIn);

            if ($block instanceof MailBlock) {
                $blocks[] = $block;
            }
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
                'blocks' => $blocks,
            ]);
        $mail = $mail->replyTo($replyTo);

        try {
            $this->mailer->send($mail);
        } catch (MailNotConfiguredException) {
            $this->logger->warning('A download link wasn\'t mailed: the site sends no emails.', ['link' => $link['id']]);
        }
    }
}
