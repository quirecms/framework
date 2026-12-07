<?php

declare(strict_types=1);

namespace Quire\Newsletter\Job;

use Quire\Jobs\Job;

/**
 * Deletes addresses never confirmed, and unsubscribed ones, {@see \Quire\Newsletter\Internal\Subscribers::KEEP_DAYS}
 * days on, and confirm links long expired. Scheduled daily.
 */
final readonly class PruneSubscribers implements Job
{
}
