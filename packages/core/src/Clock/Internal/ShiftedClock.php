<?php

declare(strict_types=1);

namespace Quire\Clock\Internal;

use Psr\Clock\ClockInterface as PsrClockInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Clock\NativeClock;

/**
 * The system's time moved by a number of seconds: time goes on, from another date. For the browser tests,
 * which run the demo site at the same date whatever day they run on (see {@see apply()}).
 *
 * @internal
 */
final readonly class ShiftedClock implements ClockInterface
{
    /** The variable that moves the time, in seconds: e.g. -14774400 for 171 days earlier */
    public const string VARIABLE = 'QUIRE_CLOCK_OFFSET';

    /**
     * The only environment where the variable counts: the browser tests' site's. PHPUnit's (test) sets the
     * time with Symfony's ClockSensitiveTrait instead, so a variable left set can't move it.
     */
    private const string ENVIRONMENT = 'dev';

    public function __construct(
        private PsrClockInterface $inner,
        private int $offset,
    ) {
    }

    /**
     * Moves Symfony's clock, which Quire's services read through the "clock" service, when the variable says
     * so, in the dev environment only: in any other, e.g. prod, the variable is ignored, as an expired link
     * or a scheduled post must never follow a moved clock there.
     *
     * @throws \InvalidArgumentException When the variable isn't a whole number of seconds
     */
    public static function apply(string $environment, mixed $offset): void
    {
        if (self::ENVIRONMENT !== $environment || null === $offset || false === $offset || '' === $offset) {
            return;
        }

        if (!\is_string($offset) || 1 !== preg_match('/^-?\d+$/', $offset)) {
            throw new \InvalidArgumentException(\sprintf('%s is a number of seconds, e.g. "-14774400".', self::VARIABLE));
        }

        // Moves the clock in place, once: a kernel booted again in the same process doesn't move it further.
        $current = Clock::get();
        Clock::set(new self($current instanceof self ? $current->inner : $current, (int) $offset));
    }

    public function now(): DatePoint
    {
        return DatePoint::createFromInterface($this->inner->now())->modify(\sprintf('%+d seconds', $this->offset));
    }

    public function sleep(float|int $seconds): void
    {
        if ($this->inner instanceof ClockInterface) {
            $this->inner->sleep($seconds);
        } else {
            new NativeClock()->sleep($seconds);
        }
    }

    public function withTimeZone(\DateTimeZone|string $timezone): static
    {
        $inner = $this->inner instanceof ClockInterface ? $this->inner->withTimeZone($timezone) : new NativeClock($timezone);

        return new self($inner, $this->offset);
    }
}
