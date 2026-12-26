<?php

declare(strict_types=1);

namespace Quire\Content\File;

/**
 * What replacing a file changed.
 *
 * @experimental
 */
final readonly class ReplacedFile
{
    /**
     * @param list<FileUse> $places       Where the new file is now
     * @param list<FileUse> $inTrash      Items in the trash, and their changes, that still use the old one
     * @param list<string>  $backInReview Changes that were approved, and wait for a review again
     */
    public function __construct(
        public array $places,
        public array $inTrash,
        public array $backInReview,
    ) {
    }
}
