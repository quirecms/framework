<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

use Quire\Media\Job\PurgeTrashedFiles;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @internal
 */
#[AsMessageHandler]
final readonly class PurgeTrashedFilesHandler
{
    public function __construct(
        private Library $library,
    ) {
    }

    public function __invoke(PurgeTrashedFiles $job): void
    {
        $this->library->purgeDue();
    }
}
