<?php

declare(strict_types=1);

namespace Quire\Forms\Job;

use Quire\Jobs\Job;

/**
 * Mails a submission to the site, and its acknowledgement to the visitor when the form sends one: in the
 * background, so a mail server that's down never loses a submission.
 *
 * @internal
 */
final readonly class NotifyAboutSubmission implements Job
{
    public function __construct(public string $submissionId)
    {
    }
}
