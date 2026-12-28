<?php

declare(strict_types=1);

namespace Quire\Forms;

use Psr\Cache\CacheItemPoolInterface;
use Quire\Forms\Internal\RenderToken;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/**
 * What protects a form visitors send, for quire/forms' forms and other extensions' own (e.g. a newsletter
 * signup): a token signed when the form is shown, for its name and what it's bound to, sent once, after a
 * person could have filled it in and within a day; the browser saying it came from the site's own page; a
 * limit per form and real address; and a field people don't see but scripts fill in.
 *
 * Show {@see token()} in a hidden "token" field and the honeypot ({@see HONEYPOT}) hidden from people and
 * assistive technology, then {@see check()} the request before anything else.
 *
 * @api
 *
 * @experimental Until a second extension besides quire/newsletter uses it
 */
final readonly class SubmissionGuard
{
    /** The field people don't see and scripts fill in */
    public const string HONEYPOT = 'website';

    /** Sendings per form and address in 15 minutes */
    public const int LIMIT = 5;

    private RateLimiterFactory $limiter;

    public function __construct(
        private RenderToken $tokens,
        #[Autowire(service: 'cache.app')]
        CacheItemPoolInterface $cache,
        LockFactory $locks,
    ) {
        $this->limiter = new RateLimiterFactory(['id' => 'quire_forms_submit', 'policy' => 'sliding_window', 'limit' => self::LIMIT, 'interval' => '15 minutes'], new CacheStorage($cache), $locks);
    }

    /**
     * @param string $name   The form's, unique to it: an extension's starts with its ID, e.g. "quire-newsletter.signup"
     * @param string $target What else it's bound to, e.g. the item whose file it delivers ("" for nothing)
     */
    public function token(string $name, string $target = ''): string
    {
        return $this->tokens->issue($name, $target);
    }

    /**
     * Checks in this order, and stops at the first that fails: where it came from, how often, the
     * honeypot, the token (spent when it passes).
     */
    public function check(Request $request, string $name, string $target = ''): GuardResult
    {
        if (!self::fromTheSite($request)) {
            return GuardResult::NotFromTheSite;
        }

        // The real address behind the site's proxy (trusted proxies), never a header a visitor sets
        if (!$this->limiter->create($name.'|'.($request->getClientIp() ?? 'unknown'))->consume()->isAccepted()) {
            return GuardResult::TooOften;
        }

        if ('' !== $request->request->getString(self::HONEYPOT)) {
            return GuardResult::Script;
        }

        return $this->tokens->spend($name, $request->request->getString('token'), $target) ? GuardResult::Passed : GuardResult::Expired;
    }

    /**
     * The browser says the request came from the site's own page: Sec-Fetch-Site, else Origin.
     */
    public static function fromTheSite(Request $request): bool
    {
        $site = $request->headers->get('Sec-Fetch-Site');

        if (null !== $site) {
            return 'same-origin' === $site;
        }

        $origin = $request->headers->get('Origin');

        return null !== $origin && $origin === $request->getSchemeAndHttpHost();
    }
}
