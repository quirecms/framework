<?php

declare(strict_types=1);

namespace Quire\Forms;

/**
 * What {@see SubmissionGuard::check()} found.
 *
 * @api
 *
 * @experimental With {@see SubmissionGuard}
 */
enum GuardResult
{
    /** Take it */
    case Passed;

    /** Not from the site's own page: refuse it (403) */
    case NotFromTheSite;

    /** Sent too often from this address: refuse it (429), keeping what was typed */
    case TooOften;

    /** A script filled in the honeypot: answer as if it worked, and keep and send nothing */
    case Script;

    /** No token, another form's, sent before, too soon or too late: show the form again (422) */
    case Expired;
}
