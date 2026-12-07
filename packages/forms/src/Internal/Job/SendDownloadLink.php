<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Job;

use Quire\Jobs\Job;

/**
 * Mails a download link: by its ID, as its secret is made only when it's sent.
 *
 * @internal
 */
final readonly class SendDownloadLink implements Job
{
    public function __construct(public string $linkId)
    {
    }
}
