<?php

declare(strict_types=1);

namespace Quire\PersonalData\Job;

use Quire\Jobs\Job;

/**
 * Runs a confirmed request for a person's data, then hands them the result (the export's download
 * link, or what was erased). A retry resumes where it stopped.
 *
 * @internal
 */
final readonly class RunPersonalDataRequest implements Job
{
    public function __construct(
        public string $requestId,
    ) {
    }
}
