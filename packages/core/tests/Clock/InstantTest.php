<?php

declare(strict_types=1);

namespace Quire\Tests\Clock;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\Clock\Instant;

final class InstantTest extends TestCase
{
    public function testADateThatSaysWhenIsParsed(): void
    {
        self::assertSame('2026-06-15T12:00:00+02:00', Instant::parse('2026-06-15 12:00:00+02')->format(\DATE_ATOM));
        self::assertSame('2026-06-15T12:00:00+02:00', Instant::parse('2026-06-15 12:00', new \DateTimeZone('Europe/Skopje'))->format(\DATE_ATOM));
        self::assertSame('2026-06-15T00:00:00+00:00', Instant::parse('2026-06-15', new \DateTimeZone('UTC'))->format(\DATE_ATOM));
        self::assertSame(1781517600, Instant::parse('@1781517600')->getTimestamp());
        self::assertNull(Instant::parseOrNull(null));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function relative(): iterable
    {
        yield 'now' => ['now'];
        yield 'today' => ['today'];
        yield 'a time without a day' => ['12:00'];
        yield 'an offset' => ['-2 minutes'];
        yield 'a date and an offset' => ['2026-06-15 +1 day'];
        yield 'a day of a month' => ['first day of next month'];
        yield 'a weekday' => ['monday'];
        yield 'nothing' => [''];
        yield 'not a date' => ['soon'];
    }

    public function testTryParseGivesNullForWhatParseRefuses(): void
    {
        self::assertNull(Instant::tryParse('tomorrow'));
        self::assertNull(Instant::tryParse('soon'));
        self::assertSame('2026-06-15T12:00:00+02:00', Instant::tryParse('2026-06-15T12:00:00+02:00')?->format(\DATE_ATOM));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function given(): iterable
    {
        yield 'a date that says when' => ['2026-12-24 18:00', '2026-12-24T18:00:00+00:00'];
        yield 'with its time zone' => ['2026-12-24 09:00 Europe/Berlin', '2026-12-24T09:00:00+01:00'];
        yield 'with its offset' => ['2026-12-24 09:00+01:00', '2026-12-24T09:00:00+01:00'];
        yield 'an offset from now' => ['+2 days', '2026-06-17T12:00:00+00:00'];
        yield 'a day and a time, in a time zone' => ['tomorrow 09:00 Europe/Berlin', '2026-06-16T09:00:00+02:00'];
        yield 'a weekday, in UTC' => ['next monday 9:00 UTC', '2026-06-22T09:00:00+00:00'];
        yield 'a timestamp' => ['@1781517600', '2026-06-15T10:00:00+00:00'];
    }

    #[DataProvider('given')]
    public function testATimeAPersonGivesIsRelativeToTheGivenNow(string $value, string $expected): void
    {
        self::assertSame($expected, Instant::from($value, new \DateTimeImmutable('2026-06-15 12:00:00+00:00'))->format(\DATE_ATOM));
    }

    public function testWhatIsNoTimeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Instant::from('soon', new \DateTimeImmutable('2026-06-15 12:00:00+00:00'));
    }

    #[DataProvider('relative')]
    public function testADateThatDependsOnWhenItIsParsedIsRefused(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Instant::parse($value);
    }
}
