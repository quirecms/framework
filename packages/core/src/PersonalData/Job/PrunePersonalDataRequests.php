<?php

declare(strict_types=1);

namespace Quire\PersonalData\Job;

use Quire\Jobs\Job;

/**
 * The daily clean-up of requests for a person's data (scheduled as "quire.prune-personal-data"):
 * unconfirmed ones expire after a week, exports are deleted after their hours, and ended requests are
 * forgotten after two years.
 *
 * @internal
 */
final readonly class PrunePersonalDataRequests implements Job
{
}
