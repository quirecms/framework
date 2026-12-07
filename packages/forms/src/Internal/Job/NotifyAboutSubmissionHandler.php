<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Job;

use Psr\Log\LoggerInterface;
use Quire\Forms\FormsSettings;
use Quire\Forms\Internal\Submissions;
use Quire\Forms\Job\NotifyAboutSubmission;
use Quire\Mail\Mail;
use Quire\Mail\Mailer;
use Quire\Mail\MailNotConfiguredException;
use Quire\Settings\Settings;
use Quire\User\Role;
use Quire\User\User;
use Quire\User\UserRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Mails a submission to the site, with the visitor's address to reply to; and, when the form says so, an
 * acknowledgement to that address with the form's confirmation and the site's name only. Nobody has checked
 * the address is the visitor's, so nothing they wrote goes to it: otherwise anyone could make the site send
 * their text to anyone.
 *
 * @internal
 */
#[AsMessageHandler]
final readonly class NotifyAboutSubmissionHandler
{
    public function __construct(
        private Submissions $submissions,
        private Mailer $mailer,
        private Settings $settings,
        private UserRepository $users,
        private LoggerInterface $logger,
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
                ->context(['form' => $label, 'rows' => $this->rows($form, $submission['values']), 'sent_at' => $submission['created_at']]);

            if (null !== $replyTo) {
                $mail = $mail->replyTo($replyTo);
            }

            $this->mailer->send($mail);
        }

        if (true === ($form['acknowledge'] ?? false) && null !== $replyTo) {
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
     * Each field's label and value, in the form's order, as the form was when it was sent.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $values By field ID
     *
     * @return list<array{label: string, value: string}>
     */
    private function rows(array $form, array $values): array
    {
        $rows = [];

        foreach (\is_array($form['fields'] ?? null) ? $form['fields'] : [] as $field) {
            if (!\is_array($field) || !\is_string($field['id'] ?? null) || !\array_key_exists($field['id'], $values)) {
                continue;
            }

            $value = $values[$field['id']];
            $rows[] = ['label' => \is_string($field['label'] ?? null) ? $field['label'] : '', 'value' => match (true) {
                \is_bool($value) => $value ? '✓' : '✗',
                \is_array($value) => implode(', ', array_map(static fn (mixed $item): string => \is_scalar($item) ? (string) $item : '', $value)),
                \is_scalar($value) => (string) $value,
                default => '',
            }];
        }

        return $rows;
    }
}
