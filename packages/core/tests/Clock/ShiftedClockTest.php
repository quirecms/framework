<?php

declare(strict_types=1);

namespace Quire\Tests\Clock;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\Clock\Internal\ShiftedClock;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class ShiftedClockTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testTimeGoesOnFromAnotherDate(): void
    {
        $clock = new ShiftedClock(new MockClock('2026-12-01 10:00:00+00:00'), -86400 * 169);

        self::assertSame('2026-06-15T10:00:00+00:00', $clock->now()->format(\DATE_ATOM));
    }

    public function testTheVariableMovesTheClockInDev(): void
    {
        self::mockTime('2026-12-01 10:00:00+00:00');
        ShiftedClock::apply('dev', '-3600');

        self::assertSame('2026-12-01T09:00:00+00:00', Clock::get()->now()->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));
    }

    public function testBootingAgainDoesntMoveItFurther(): void
    {
        self::mockTime('2026-12-01 10:00:00+00:00');
        ShiftedClock::apply('dev', '-3600');
        ShiftedClock::apply('dev', '-3600');

        self::assertSame('2026-12-01T09:00:00+00:00', Clock::get()->now()->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notMoved(): iterable
    {
        yield 'prod' => ['prod'];
        yield 'test, where PHPUnit sets the time' => ['test'];
        yield 'another name' => ['staging'];
        yield 'a near miss' => ['Dev'];
        yield 'none' => [''];
    }

    #[DataProvider('notMoved')]
    public function testTheVariableIsIgnoredAnywhereElse(string $environment): void
    {
        $before = self::mockTime('2026-12-01 10:00:00+00:00');
        ShiftedClock::apply($environment, '-3600');

        self::assertSame($before, Clock::get());
    }

    public function testNoVariableMovesNothing(): void
    {
        $before = self::mockTime('2026-12-01 10:00:00+00:00');

        foreach ([null, false, ''] as $unset) {
            ShiftedClock::apply('dev', $unset);
        }

        self::assertSame($before, Clock::get());
    }

    public function testAVariableThatIsNoNumberOfSecondsIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ShiftedClock::apply('dev', '2026-06-15');
    }
}
