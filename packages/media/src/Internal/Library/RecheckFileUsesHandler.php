<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

use Quire\Content\Check\CheckResults;
use Quire\Content\ContentFiles;
use Quire\Content\ContentRepository;
use Quire\Media\Job\RecheckFileUses;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @internal
 */
#[AsMessageHandler]
final readonly class RecheckFileUsesHandler
{
    public function __construct(
        private ContentFiles $files,
        private ContentRepository $content,
        private CheckResults $results,
    ) {
    }

    public function __invoke(RecheckFileUses $job): void
    {
        $items = [];

        foreach ($this->files->uses([$job->fileId])[$job->fileId] ?? [] as $use) {
            if (null === $use->pendingRevisionId && !$use->trashed) {
                $items[] = $use->contentId;
            }
        }

        foreach ($this->content->findMany(array_values(array_unique($items))) as $item) {
            $this->results->refresh($item);
        }
    }
}
