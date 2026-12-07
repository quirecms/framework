<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal\Job;

use Quire\Jobs\Job;

/**
 * Sends an issue's next batch, then queues the one after a minute later.
 *
 * @internal
 */
final readonly class SendIssue implements Job
{
    public function __construct(
        public string $issueId,
    ) {
    }
}
