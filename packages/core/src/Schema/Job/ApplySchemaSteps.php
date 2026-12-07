<?php

declare(strict_types=1);

namespace Quire\Schema\Job;

use Quire\Jobs\Job;

/**
 * Moves the data of schema changes made in the admin, and finishes them once it has moved: sent when a
 * change opens a step, hourly as "quire.apply-schema-steps", and after the migrations ran, so a step
 * left open (a worker stopped, a backup restored without its job queue) always resumes.
 *
 * @internal
 */
final readonly class ApplySchemaSteps implements Job
{
}
