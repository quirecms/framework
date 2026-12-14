<?php

declare(strict_types=1);

namespace Quire\User\Mail;

use Psr\Clock\ClockInterface;
use Quire\Http\SiteAddress;
use Quire\Mail\Internal\Postman;
use Quire\Mail\Mail;
use Quire\Settings\Settings;
use Quire\Translation\Labels;
use Quire\User\AccountSettings;
use Quire\User\User;
use Symfony\Component\Mime\Address;

/**
 * The emails Quire sends users: a link to reset their password, a link to confirm their email, and a
 * note that they already have an account, through {@see Postman}: rendered when sent, in the site's
 * language. Themes can replace the templates in templates/email/. They come from the site's sender
 * (setting "quire.mail.from", or noreply@ the site's domain).
 *
 * Unlike extensions' emails ({@see \Quire\Mail\Mailer}), they don't refuse to send when no mail server
 * is set: with "null://" they're dropped, as before, so a sign-up or an invitation doesn't fail on a site
 * without mail; the admin warns about it instead.
 *
 * Links point at the site's configured address ("framework.router.default_uri"), not at whatever host
 * the request named, so a forged Host header can't send someone's link to another site. Without that
 * address, the request's host is used only when it's checked against "framework.trusted_hosts".
 *
 * @internal
 */
final readonly class UserMailer
{
    public const string RESET_LIFETIME = 'PT1H';

    public const string VERIFICATION_LIFETIME = 'P2D';

    public const string INVITATION_LIFETIME = 'P7D';

    public const string PASSWORD_CHANGE_LIFETIME = 'P1D';

    public function __construct(
        private Settings $settings,
        private SiteAddress $address,
        private Labels $labels,
        private Postman $postman,
        private ClockInterface $clock,
    ) {
    }

    public function sender(): Address
    {
        return $this->postman->sender();
    }

    public function sendPasswordReset(User $user, string $token): void
    {
        $this->send($user, 'password_reset', 'Reset your password', [
            'url' => $this->link('quire_reset_password', ['token' => $token]),
        ]);
    }

    /**
     * For a user an admin added: a link to choose their password, so nobody else ever knows it.
     */
    public function sendInvitation(User $user, string $token, ?User $invitedBy = null): void
    {
        $this->send($user, 'invitation', 'You’re invited to {site}', [
            'url' => $this->link('quire_welcome', ['token' => $token]),
            'invited_by' => $invitedBy,
            'role' => $this->labels->mainRole($user->roles),
        ]);
    }

    /**
     * For a user someone who manages them asked to choose a new password: a link, so nobody else knows
     * it. Their password keeps working until they choose another.
     */
    public function sendPasswordChange(User $user, string $token, ?User $askedBy = null): void
    {
        $this->send($user, 'password_change', 'Choose a new password for {site}', [
            'url' => $this->link('quire_new_password', ['token' => $token]),
            'asked_by' => $askedBy,
        ]);
    }

    /**
     * To a user's old address, when someone else changed it: the owner learns of it, even when the new
     * address is someone else's.
     *
     * @param User $before The user with their old address
     */
    public function sendEmailChanged(User $before, string $newEmail, ?User $changedBy = null): void
    {
        $this->send($before, 'email_changed', 'Your email address on {site} was changed', [
            'new_email' => $newEmail,
            'changed_by' => $changedBy,
        ]);
    }

    public function sendVerification(User $user, string $token): void
    {
        $this->send($user, 'verify_email', 'Confirm your email address', [
            'url' => $this->link('quire_verify_email', ['token' => $token]),
        ]);
    }

    /**
     * For someone who tried to register with an email that has an account: the owner learns of it, and
     * the site doesn't tell the person registering whether the email has an account.
     */
    public function sendAccountExists(User $user): void
    {
        $this->send($user, 'account_exists', 'You already have an account', [
            'login_url' => $this->link('quire_login'),
            'reset_url' => $this->settings->getBool(AccountSettings::PASSWORD_RESET) ? $this->link('quire_forgot_password') : null,
        ]);
    }

    /**
     * A test e-mail for someone setting up the site, to their own address: that the site can send.
     */
    public function sendTest(User $user): void
    {
        $this->send($user, 'mail_test', 'A test e-mail from {site}', ['home_url' => $this->link('quire_home')]);
    }

    /**
     * That a protected permission was given or taken back in the admin: to the site's security contact and
     * the others who can give them out.
     *
     * @param list<string> $abilities
     * @param User|null    $person    Who got or lost the role, or null when the role did
     * @param string|null  $role      Null when the person got or lost it on their own
     * @param int          $reaches   How many active users have it now
     * @param bool         $mapped    Whether users mapped from the host application may too, who aren't counted
     */
    public function sendStrictGrant(string $address, User $actor, array $abilities, ?string $role, ?User $person, int $reaches, bool $mapped, bool $given): void
    {
        $timezone = new \DateTimeZone($this->settings->getString('site.timezone'));
        $this->postman->send(Mail::to($address)
            ->template('email/strict_grant')
            ->subject($given ? 'A protected permission was given on {site}' : 'A protected permission was taken back on {site}', ['site' => $this->settings->getString('site.title')], 'quire')
            ->context(['actor' => $actor, 'abilities' => $abilities, 'role' => $role, 'person' => $person, 'reaches' => $reaches, 'mapped' => $mapped, 'given' => $given, 'at' => $this->clock->now()->setTimezone($timezone)->format('Y-m-d H:i').' ('.$timezone->getName().')']));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function send(User $user, string $template, string $subject, array $context): void
    {
        if (null === $user->email) {
            return;
        }

        $this->postman->send(Mail::to($user->email, $user->displayName)
            ->template('email/'.$template)
            ->subject($subject, ['site' => $this->settings->getString('site.title')], 'quire')
            ->context([...$context, 'user' => $user]));
    }

    /**
     * @param array<string, string> $parameters
     */
    private function link(string $route, array $parameters = []): string
    {
        return $this->address->generateLink($route, $parameters);
    }
}
