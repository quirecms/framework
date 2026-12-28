<?php

declare(strict_types=1);

namespace Quire\Media\Internal;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/**
 * How many files a person may upload in an hour, in the editor and in the library together.
 *
 * @internal
 */
final readonly class UploadLimit
{
    public const int PER_HOUR = 60;

    private RateLimiterFactory $limiter;

    public function __construct(
        #[Autowire(service: 'quire.rate_limiter')]
        CacheItemPoolInterface $cache,
        LockFactory $locks,
    ) {
        $this->limiter = new RateLimiterFactory(['id' => 'quire_media_upload', 'policy' => 'sliding_window', 'limit' => self::PER_HOUR, 'interval' => '1 hour'], new CacheStorage($cache), $locks);
    }

    /**
     * Counts one upload; false when there were too many.
     */
    public function accepts(?string $userId): bool
    {
        return $this->limiter->create($userId ?? 'anonymous')->consume()->isAccepted();
    }
}
