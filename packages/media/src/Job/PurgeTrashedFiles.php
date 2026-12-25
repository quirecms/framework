<?php

declare(strict_types=1);

namespace Quire\Media\Job;

use Quire\Jobs\Job;

/**
 * Deletes files that have been in the library's trash for the site's number of days (scheduled daily as
 * "quire-media.purge-trash").
 *
 * @api
 */
final readonly class PurgeTrashedFiles implements Job
{
}
