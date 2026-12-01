<?php

declare(strict_types=1);

namespace Quire\Clock;

/**
 * Parses a date that says when, such as a stored "2026-06-15 12:00:00+02", never one that depends on when
 * it's parsed ("now", "today", "-2 minutes", a time without a day): the time comes from the clock
 * (Psr\Clock\ClockInterface), so that a test can set it.
 *
 * @internal
 */
final class Instant
{
    /**
     * How to give the database a time: to the microsecond, which it rounds to its column's precision, as
     * it does its own now().
     */
    public const string SQL = 'Y-m-d H:i:s.uP';

    /**
     * @throws \InvalidArgumentException When the date is relative, or not a date
     */
    public static function parse(string $value, ?\DateTimeZone $timezone = null): \DateTimeImmutable
    {
        if (1 === preg_match('/^@-?\d+(?:\.\d+)?$/', $value)) {
            return new \DateTimeImmutable($value);
        }

        $parsed = date_parse($value);

        if (0 !== $parsed['error_count'] || false === $parsed['year'] || false === $parsed['month'] || false === $parsed['day'] || isset($parsed['relative'])) {
            throw new \InvalidArgumentException(\sprintf('"%s" isn\'t a date that says when: it needs a year, a month and a day, and no relative part.', $value));
        }

        try {
            return new \DateTimeImmutable($value, $timezone);
        } catch (\DateMalformedStringException $e) {
            throw new \InvalidArgumentException(\sprintf('"%s" isn\'t a date.', $value), $e->getCode(), previous: $e);
        }
    }

    public static function parseOrNull(?string $value, ?\DateTimeZone $timezone = null): ?\DateTimeImmutable
    {
        return null === $value ? null : self::parse($value, $timezone);
    }

    /**
     * Like {@see parse()}, null when the value isn't a date that says when.
     */
    public static function tryParse(string $value, ?\DateTimeZone $timezone = null): ?\DateTimeImmutable
    {
        try {
            return self::parse($value, $timezone);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * A time a person gave, which may be relative to now, e.g. "2026-12-24 18:00", "+2 days" or
     * "tomorrow 09:00 Europe/Berlin": relative to the given time (the clock's) rather than the system's. A
     * time zone in the value is the one it's in; otherwise the given time's.
     *
     * @throws \InvalidArgumentException When it isn't a time
     */
    public static function from(string $value, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $parsed = date_parse($value);

        if (0 !== $parsed['error_count'] || '' === trim($value)) {
            throw new \InvalidArgumentException(\sprintf('"%s" isn\'t a time.', $value));
        }

        try {
            $zone = match ($parsed['zone_type'] ?? null) {
                1 => \is_int($parsed['zone'] ?? null) ? self::offset($parsed['zone']) : null,
                2 => \is_string($parsed['tz_abbr'] ?? null) ? new \DateTimeZone($parsed['tz_abbr']) : null,
                3 => \is_string($parsed['tz_id'] ?? null) ? new \DateTimeZone($parsed['tz_id']) : null,
                default => null,
            };

            // modify() reads the value as new DateTimeImmutable() would, from $now instead of the system's time
            return ($zone instanceof \DateTimeZone ? $now->setTimezone($zone) : $now)->modify($value);
        } catch (\DateMalformedStringException|\DateInvalidTimeZoneException $e) {
            throw new \InvalidArgumentException(\sprintf('"%s" isn\'t a time.', $value), $e->getCode(), previous: $e);
        }
    }

    /**
     * @param int $seconds East of UTC
     */
    private static function offset(int $seconds): \DateTimeZone
    {
        return new \DateTimeZone(\sprintf('%s%02d:%02d', $seconds < 0 ? '-' : '+', intdiv(abs($seconds), 3600), intdiv(abs($seconds) % 3600, 60)));
    }
}
