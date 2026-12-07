<?php

declare(strict_types=1);

namespace Quire\Media\Internal;

use Quire\Media\Job\PruneUploads;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @internal
 */
#[AsMessageHandler]
final readonly class PruneUploadsHandler
{
    public function __construct(
        private Uploads $uploads,
    ) {
    }

    public function __invoke(PruneUploads $job): void
    {
        $this->uploads->prune();
    }
}
