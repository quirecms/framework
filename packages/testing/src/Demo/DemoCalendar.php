<?php

declare(strict_types=1);

namespace Quire\Testing\Demo;

/**
 * When the demo site's posts went live, from when it's made: the newest some minutes or days before it,
 * the others on fixed days of the months before its month, so the posts list groups them the same way
 * whenever it's made.
 */
final readonly class DemoCalendar
{
    /** The start of the month $now is in, in the site's time zone */
    private \DateTimeImmutable $monthStart;

    public function __construct(
        private \DateTimeImmutable $now,
        \DateTimeZone $timezone,
    ) {
        $this->monthStart = $now->setTimezone($timezone)->modify('first day of this month')->setTime(0, 0);
    }

    /**
     * Some minutes ago.
     */
    public function recent(int $minutes): \DateTimeImmutable
    {
        return $this->now->modify(\sprintf('-%d minutes', $minutes));
    }

    /**
     * Post $i of $count, spread over the two years before this month, more of them recently.
     */
    public function spread(int $i, int $count): \DateTimeImmutable
    {
        return $this->monthsAgo(1 + (int) (23 * ($i / max(1, $count)) ** 1.6), $i);
    }

    /**
     * A day of a month before this one, the same for the same post ($i) whatever today's date is: the
     * 1st to the 21st, so more than 7 days before this month (February has 28).
     */
    public function monthsAgo(int $months, int $i): \DateTimeImmutable
    {
        return $this->monthStart->modify(\sprintf('-%d months', $months))->modify(\sprintf('+%d days', $i * 11 % 21))->setTime(9 + $i % 9, $i * 13 % 60);
    }
}
