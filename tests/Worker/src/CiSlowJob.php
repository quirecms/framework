<?php

declare(strict_types=1);

namespace App\Ci;

use Quire\Jobs\Job;

/**
 * CI only: a job that takes a few seconds, to stop the worker while it runs (.github/workflows/ci.yaml).
 */
final readonly class CiSlowJob implements Job
{
    public function __construct(public string $marker, public int $seconds)
    {
    }
}
