<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

/**
 * A file in the library, which any item may use.
 *
 * @internal
 */
final readonly class LibraryFile
{
    /**
     * @param string                $id  The stored object's
     * @param array<string, string> $alt What an image shows, by language
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $type,
        public int $size,
        public string $disk,
        public ?int $width,
        public ?int $height,
        public array $alt,
        public ?string $thumbnailId,
        public ?string $addedBy,
        public \DateTimeImmutable $addedAt,
        public ?\DateTimeImmutable $trashedAt,
    ) {
    }

    public function isTrashed(): bool
    {
        return $this->trashedAt instanceof \DateTimeImmutable;
    }
}
