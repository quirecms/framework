<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

/**
 * One page of the library's files, newest first.
 *
 * @internal
 */
final readonly class LibraryPage
{
    /**
     * @param array<string, LibraryFile> $files By ID
     * @param int                        $total How many match, on all pages
     */
    public function __construct(
        public array $files,
        public int $total,
        public int $page,
        public int $pages,
    ) {
    }
}
