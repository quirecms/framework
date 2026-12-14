<?php

declare(strict_types=1);

namespace Quire\User\Mail;

use Quire\Mail\Internal\Transports;
use Quire\User\User;
use Symfony\Component\Mime\Address;

/**
 * Whether the site can send e-mails, for admin interfaces: whether the transport it uses sends
 * ("framework.mailer", usually MAILER_DSN, set by whoever runs the site, which holds a secret and is
 * never shown), and a test e-mail to the person asking.
 *
 * @api
 */
final readonly class MailSetup
{
    public function __construct(
        private UserMailer $mailer,
        private Transports $transports,
    ) {
    }

    /**
     * Whether a transport that sends is set: not none, and not "null://" (which drops every e-mail).
     */
    public function configured(): bool
    {
        return $this->transports->configured();
    }

    /**
     * Who the site's e-mails come from, as they're sent: the setting, or the site's title and noreply@ its domain.
     */
    public function sender(): Address
    {
        return $this->mailer->sender();
    }

    /**
     * Sends the test e-mail to the user's own address.
     *
     * @throws \LogicException when they have no confirmed address
     */
    public function sendTest(User $user): void
    {
        if (!$user->hasVerifiedEmail()) {
            throw new \LogicException('A test e-mail goes only to your own confirmed address: confirm your e-mail address first.');
        }

        $this->mailer->sendTest($user);
    }
}
