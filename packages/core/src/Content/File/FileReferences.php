<?php

declare(strict_types=1);

namespace Quire\Content\File;

/**
 * Everything in content that refers to a stored file, kept revisions included.
 *
 * @experimental
 */
final readonly class FileReferences
{
    /**
     * @param list<string> $items     Every item that refers to it: itself, in a kept revision or in its changes
     * @param int          $revisions How many kept revisions do
     * @param int          $pending   How many changes, not published yet, do
     */
    public function __construct(
        public array $items,
        public int $revisions,
        public int $pending,
    ) {
    }

    /**
     * @internal
     *
     * @param list<array{item: string, revision_id: ?string, pending_revision_id: ?string, ...}> $rows
     */
    public static function of(array $rows): self
    {
        return new self(
            array_values(array_unique(array_column($rows, 'item'))),
            \count(array_filter(array_column($rows, 'revision_id'), \is_string(...))),
            \count(array_filter(array_column($rows, 'pending_revision_id'), \is_string(...))),
        );
    }
}
