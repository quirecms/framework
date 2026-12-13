<?php

declare(strict_types=1);

namespace Quire\User\Security;

use Psr\Clock\ClockInterface;
use Quire\User\CurrentUser;
use Quire\User\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Security\Http\Authenticator\RememberMeAuthenticator;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * "Confirm it's you": before someone changes another person's access, runs new code (an extension,
 * a theme) or rewrites settings wholesale, they show again that they're the person signed in, by their
 * password or, without one (single sign-on), by signing in again. It holds for a few minutes, as GitHub's
 * "sudo mode" does, so a session left open or taken over isn't enough on its own.
 *
 * Signing in counts as confirming. Outside a request (the command line) there's nothing to confirm. Without
 * a session, e.g. in an application's stateless API, nothing can hold a confirmation: it's never fresh there,
 * so what needs one is refused.
 *
 * @api
 */
final readonly class Confirmation
{
    /** How long a confirmation holds, in seconds */
    public const int LIFETIME = 600;

    /** What actions say when they need it; the admin shows the way to confirm with it */
    public const string REFUSAL = 'Confirm it\'s you first: this changes who may do what on the site.';

    private const string SESSION_KEY = 'quire.confirmed_at';

    public function __construct(
        private RequestStack $requests,
        private CurrentUser $users,
        private PasswordHasherFactoryInterface $hashers,
        private FormThrottle $throttle,
        private ClockInterface $clock,
        private Security $security,
    ) {
    }

    /**
     * Whether the person signed in confirmed it's them in the last few minutes. True outside a request.
     */
    public function isFresh(): bool
    {
        $request = $this->requests->getMainRequest();

        if (!$request instanceof Request) {
            return true;
        }

        $at = $this->session($request)?->get(self::SESSION_KEY);
        $now = $this->clock->now()->getTimestamp();

        return \is_int($at) && $at > $now - self::LIFETIME && $at <= $now;
    }

    /**
     * Null when fresh, otherwise {@see self::REFUSAL}: for actions' denied().
     */
    public function refusal(): ?string
    {
        return $this->isFresh() ? null : self::REFUSAL;
    }

    /**
     * Whether the person signed in can confirm with a password; without one, they sign in again.
     */
    public function byPassword(): bool
    {
        $user = $this->users->get();

        return $user instanceof User && null !== $user->passwordHash;
    }

    /**
     * Checks the password of the person signed in, and on success holds the confirmation. Counted like
     * the sign-in form's attempts, so it can't be used to guess; the right one starts the count again.
     */
    public function confirm(#[\SensitiveParameter] string $password): bool
    {
        $request = $this->requests->getMainRequest();
        $user = $this->users->get();

        $session = $request instanceof Request ? $this->session($request) : null;

        if (!$request instanceof Request || !$session instanceof SessionInterface || !$user instanceof User || null === $user->passwordHash || !$this->throttle->allows('confirm|'.$user->id, $request)) {
            return false;
        }

        if (!$this->hashers->getPasswordHasher(User::class)->verify($user->passwordHash, $password)) {
            return false;
        }

        $this->throttle->reset('confirm|'.$user->id, $request);
        $this->hold($session);

        return true;
    }

    /**
     * Signing in is confirming: by password, a link or single sign-on alike. Not coming back with the
     * "remember me" cookie: that's the session taken along, not the person showing it's them.
     */
    #[AsEventListener]
    public function signedIn(LoginSuccessEvent $event): void
    {
        $session = $event->getAuthenticator() instanceof RememberMeAuthenticator ? null : $this->session($event->getRequest());

        if ($session instanceof SessionInterface) {
            $this->hold($session);
        }
    }

    private function hold(SessionInterface $session): void
    {
        $session->set(self::SESSION_KEY, $this->clock->now()->getTimestamp());
    }

    /**
     * Null where the firewall or the route is stateless: Symfony calls signedIn() for every firewall, an
     * application's own included, and reading a session there is already using it.
     */
    private function session(Request $request): ?SessionInterface
    {
        $stateless = $request->attributes->getBoolean('_stateless') || true === $this->security->getFirewallConfig($request)?->isStateless();

        return $stateless || !$request->hasSession() ? null : $request->getSession();
    }
}
