<?php

declare(strict_types=1);

namespace App\Ci;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * CI only: writes "started" in its marker file, waits, then "finished". A job cut short leaves only
 * "started"; one that ran twice has two "started".
 */
#[AsMessageHandler]
final readonly class CiSlowJobHandler
{
    public function __invoke(CiSlowJob $job): void
    {
        file_put_contents($job->marker, "started\n", \FILE_APPEND);
        // Busy until then, as a job doing work is: a signal ends a sleep() early, not this.
        $until = microtime(true) + $job->seconds;
        while (microtime(true) < $until) {
            usleep(100_000);
        }
        file_put_contents($job->marker, "finished\n", \FILE_APPEND);
    }
}
