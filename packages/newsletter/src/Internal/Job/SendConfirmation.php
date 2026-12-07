<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal\Job;

use Quire\Jobs\Job;

/**
 * Mails a pending subscriber a link to confirm. The link is made when it's sent: no secret waits in the
 * queue.
 *
 * @internal
 */
final readonly class SendConfirmation implements Job
{
    public function __construct(
        public string $subscriberId,
    ) {
    }
}
