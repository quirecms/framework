<?php

declare(strict_types=1);

namespace Quire\Media\Job;

use Quire\Jobs\Job;

/**
 * Checks again the items that use a file of the library, after its alt text changed: items without a text
 * of their own show it.
 *
 * @api
 */
final readonly class RecheckFileUses implements Job
{
    public function __construct(
        public string $fileId,
    ) {
    }
}
