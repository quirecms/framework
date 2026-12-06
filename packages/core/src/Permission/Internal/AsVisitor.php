<?php

declare(strict_types=1);

namespace Quire\Permission\Internal;

use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Runs code as a visitor who isn't signed in, whoever's request it is, then puts the request's user
 * back: for what's made once and served to everyone (a cached list, the sitemap), so it never shows a
 * members-only item, nor one an extension's rule shows only to some.
 *
 * @internal
 */
final readonly class AsVisitor
{
    public function __construct(
        private TokenStorageInterface $tokens,
    ) {
    }

    /**
     * @template T
     *
     * @param \Closure(): T $code
     *
     * @return T
     */
    public function run(\Closure $code): mixed
    {
        $token = $this->tokens->getToken();
        $this->tokens->setToken(null);

        try {
            return $code();
        } finally {
            $this->tokens->setToken($token);
        }
    }
}
