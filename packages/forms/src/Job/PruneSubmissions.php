<?php

declare(strict_types=1);

namespace Quire\Forms\Job;

use Quire\Jobs\Job;

/**
 * Removes the values of submissions kept as long as their fields say (scheduled daily as
 * "quire-forms.prune"), and submissions left with none.
 *
 * @api
 */
final readonly class PruneSubmissions implements Job
{
}
