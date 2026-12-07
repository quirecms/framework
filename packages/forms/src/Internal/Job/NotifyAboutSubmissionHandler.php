<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Job;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Quire\Forms\FormsSettings;
use Quire\Forms\Internal\SubmissionRows;
use Quire\Forms\Internal\Submissions;
use Quire\Forms\Job\NotifyAboutSubmission;
use Quire\Mail\Mail;
use Quire\Mail\Mailer;
use Quire\Mail\MailNotConfiguredException;
use Quire\Settings\Settings;
use Quire\User\Role;
use Quire\User\User;
use Quire\User\UserRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Mails a submission to the site, with the visitor's address to reply to; and, when the form says so, an
 * acknowledgement to that address with the form's confirmation and the site's name only. Nobody has checked
 * the address is the visitor's, so nothing they wrote goes to it: otherwise anyone could make the site send
 * their text to anyone. And at most one a day to an address, whichever form, so someone sending from many
 * networks can't aim the site's mail at someone.
 *
 * @internal
 */
#[AsMessageHandler]
final readonly class NotifyAboutSubmissionHandler
{
    /** One acknowledgement per address in this many seconds */
    public const int ACKNOWLEDGE_EVERY = 86_400;

    public function __construct(
        private Submissions $submissions,
        private Mailer $mailer,
        private Settings $settings,
        private UserRepository $users,
        private LoggerInterface $logger,
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $sent,
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(NotifyAboutSubmission $job): void
    {
        try {
            $this->notify($job);
        } catch (MailNotConfiguredException) {
            // Kept all the same, and listed in the admin; "quire:about" says the site sends no emails
            $this->logger->warning('A form\'s submission wasn\'t mailed: the site sends no emails.', ['submission' => $job->submissionId]);
        }
    }

    private function notify(NotifyAboutSubmission $job): void
    {
        $submission = $this->submissions->find($job->submissionId);

        if (null === $submission) {
            return; // deleted meanwhile
        }

        $form = $submission['definition'];
        $label = \is_string($form['label'] ?? null) ? $form['label'] : $submission['form'];
        $replyTo = $submission['subject_email'];

        foreach ($this->recipients($form) as $address) {
            $mail = Mail::to($address)
                ->template('@quire_forms/email/submission')
                ->subject('New submission of "{form}"', ['form' => $label], 'quire-forms')
                ->context(['form' => $label, 'rows' => SubmissionRows::of($form, $submission['values']), 'sent_at' => $submission['created_at']]);

            if (null !== $replyTo) {
                $mail = $mail->replyTo($replyTo);
            }

            $this->mailer->send($mail);
        }

        if (true === ($form['acknowledge'] ?? false) && null !== $replyTo && $this->firstToday($replyTo)) {
            $this->mailer->send(Mail::to($replyTo)
                ->template('@quire_forms/email/acknowledgement')
                ->subject('We received your message', [], 'quire-forms')
                ->context(['confirmation' => \is_string($form['confirmation'] ?? null) ? $form['confirmation'] : null]));
        }
    }

    /**
     * The form's own addresses, else the setting's, else the site's admins'.
     *
     * @param array<string, mixed> $form
     *
     * @return list<string>
     */
    private function recipients(array $form): array
    {
        $own = \is_array($form['notify'] ?? null) ? array_values(array_filter($form['notify'], \is_string(...))) : [];

        if ([] !== $own) {
            return $own;
        }

        $setting = $this->settings->getString(FormsSettings::NOTIFY_TO);
        $parts = preg_split('/[\s,;]+/', $setting, flags: \PREG_SPLIT_NO_EMPTY);
        $listed = array_values(array_filter(false === $parts ? [] : $parts, static fn (string $address): bool => false !== filter_var($address, \FILTER_VALIDATE_EMAIL)));

        if ([] !== $listed) {
            return $listed;
        }

        return array_values(array_filter(array_map(static fn (User $user): ?string => $user->email, $this->users->all(Role::ADMIN)), \is_string(...)));
    }

    /**
     * Whether no acknowledgement went to the address in the last day; notes this one if so. The address is
     * kept only as a keyed hash that expires.
     */
    private function firstToday(string $address): bool
    {
        $item = $this->sent->getItem('quire_forms_ack_'.hash_hmac('sha256', mb_strtolower($address), 'quire-forms-ack|'.$this->secret));

        $now = $this->clock->now()->getTimestamp();
        $last = $item->get();

        if ($item->isHit() && \is_int($last) && $now - $last < self::ACKNOWLEDGE_EVERY) {
            return false;
        }

        // When it was sent, by the site's clock; the cache's own expiry only clears it away
        $this->sent->save($item->set($now)->expiresAfter(self::ACKNOWLEDGE_EVERY + 3600));

        return true;
    }
}
