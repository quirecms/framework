<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/**
 * How often one address may be signed up: {@see PER_DAY} times a day, and not again within
 * {@see RESEND_SECONDS}. Counted for every address alike, on the list or not, so the answers never tell
 * them apart. Kept in the cache under a keyed hash of the address, never the address itself.
 *
 * @internal
 */
final readonly class AddressLimits
{
    public const int PER_DAY = 3;

    public const int RESEND_SECONDS = 60;

    private RateLimiterFactory $daily;

    private RateLimiterFactory $resend;

    public function __construct(
        #[Autowire(service: 'cache.app')]
        CacheItemPoolInterface $cache,
        LockFactory $locks,
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {
        $storage = new CacheStorage($cache);
        $this->daily = new RateLimiterFactory(['id' => 'quire_newsletter_address', 'policy' => 'sliding_window', 'limit' => self::PER_DAY, 'interval' => '1 day'], $storage, $locks);
        $this->resend = new RateLimiterFactory(['id' => 'quire_newsletter_resend', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => self::RESEND_SECONDS.' seconds'], $storage, $locks);
    }

    /**
     * Counts a signup of the address.
     *
     * @return 'ok'|'soon'|'limit' soon: one under a minute ago (not counted); limit: too many today
     */
    public function take(string $email): string
    {
        $key = $this->key($email);

        if (!$this->resend->create($key)->consume()->isAccepted()) {
            return 'soon';
        }

        return $this->daily->create($key)->consume()->isAccepted() ? 'ok' : 'limit';
    }

    /**
     * Forgets the address's counts, when its data is erased.
     */
    public function forget(string $email): void
    {
        $key = $this->key($email);
        $this->daily->create($key)->reset();
        $this->resend->create($key)->reset();
    }

    private function key(string $email): string
    {
        return hash_hmac('sha256', 'quire-newsletter|'.mb_strtolower($email), $this->secret);
    }
}
