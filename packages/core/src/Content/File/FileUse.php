<?php

declare(strict_types=1);

namespace Quire\Content\File;

/**
 * One place that uses a stored file: a field, or a text with the file's address in it, of an item or of
 * changes to it that aren't published yet.
 *
 * @experimental
 */
final readonly class FileUse
{
    /**
     * @param string      $contentId         The item
     * @param string      $property          "fields.<name>", "body" or "excerpt"
     * @param string|null $pendingRevisionId The changes that use it; null for the item itself
     * @param bool        $trashed           Whether the item is in the trash
     */
    public function __construct(
        public string $objectId,
        public string $contentId,
        public string $property,
        public ?string $pendingRevisionId = null,
        public bool $trashed = false,
    ) {
    }
}
