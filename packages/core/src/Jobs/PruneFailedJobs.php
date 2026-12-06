<?php

declare(strict_types=1);

namespace Quire\Jobs;

/**
 * Deletes jobs that failed after their retries (in "quire_failed") once they're older than
 * "quire.jobs.failed_retention_days" days (scheduled daily as "quire.prune-failed-jobs"). A failed job
 * holds what it was given, e.g. an email with its links, so it isn't kept for longer than a look and a
 * retry need.
 *
 * @api
 */
final readonly class PruneFailedJobs implements Job
{
    /** Setting: for how many days failed jobs are kept, at least 1 */
    public const string RETENTION_SETTING = 'quire.jobs.failed_retention_days';
}
