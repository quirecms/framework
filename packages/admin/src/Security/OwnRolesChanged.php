<?php

declare(strict_types=1);

namespace Quire\Admin\Security;

use Quire\User\User;
use Quire\User\UserRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Keeps someone signed in who changed their own roles and gave their password for it. Symfony signs out
 * whoever's roles aren't those they signed in with, on their next request. That stays so for everyone else,
 * for their own other sessions, and for a kind of sign-in that isn't known here.
 *
 * @internal
 */
final readonly class OwnRolesChanged
{
    public function __construct(
        private TokenStorageInterface $tokens,
        private UserRepository $users,
        private Security $security,
    ) {
    }

    /**
     * Only once the change is stored, after a check of their password in this request.
     */
    public function staySignedIn(Request $request): void
    {
        $token = $this->tokens->getToken();
        $user = $token?->getUser();

        if (!$token instanceof TokenInterface || !$user instanceof User || !$request->hasSession() || $request->attributes->getBoolean('_stateless') || false !== $this->security->getFirewallConfig($request)?->isStateless()) {
            return;
        }

        $now = $this->users->find($user->id);

        if (!$now instanceof User || !$now->isActive() || $now->roles === $user->roles) {
            return;
        }

        // The same kind of sign-in as before. Exactly these: seeing the site as someone else is a subclass
        $renewed = match ($token::class) {
            UsernamePasswordToken::class => new UsernamePasswordToken($now, $token->getFirewallName(), $now->getRoles()),
            PostAuthenticationToken::class => new PostAuthenticationToken($now, $token->getFirewallName(), $now->getRoles()),
            RememberMeToken::class => new RememberMeToken($now, $token->getFirewallName()),
            default => null,
        };

        if (null === $renewed) {
            return;
        }

        $renewed->setAttributes($token->getAttributes());
        $this->tokens->setToken($renewed);
        // Other rights, another session ID, as at sign-in. When they last confirmed it's them stays as it was
        $request->getSession()->migrate(true);
    }
}
