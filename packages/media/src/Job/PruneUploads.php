<?php

declare(strict_types=1);

namespace Quire\Media\Job;

use Quire\Jobs\Job;

/**
 * Forgets uploads older than the storage collector's grace period (scheduled daily as
 * "quire-media.prune-uploads"): files no item uses are then collected.
 *
 * @api
 */
final readonly class PruneUploads implements Job
{
}
