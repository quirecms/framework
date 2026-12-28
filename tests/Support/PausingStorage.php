<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

/**
 * A rate limiter's storage that waits between reading a state and handing it back, so requests handled at
 * the same time all read it before any of them saves it, unless something makes them take turns.
 */
final readonly class PausingStorage implements StorageInterface
{
    public function __construct(
        private StorageInterface $storage,
        private int $pauseMicroseconds,
    ) {
    }

    public function save(LimiterStateInterface $limiterState): void
    {
        $this->storage->save($limiterState);
    }

    public function fetch(string $limiterStateId): ?LimiterStateInterface
    {
        $state = $this->storage->fetch($limiterStateId);
        usleep($this->pauseMicroseconds);

        return $state;
    }

    public function delete(string $limiterStateId): void
    {
        $this->storage->delete($limiterStateId);
    }
}
