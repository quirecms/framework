<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Job;

use Quire\Jobs\Job;

/**
 * Hands a ticked opt-in to its action, after the submission is kept.
 *
 * @internal
 */
final readonly class RunOptIn implements Job
{
    public function __construct(
        public string $submissionId,
        public string $field,
    ) {
    }
}
