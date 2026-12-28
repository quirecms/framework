<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Admin;

use Quire\Media\FileField;
use Quire\Media\Internal\Library\LibraryFile;
use Quire\Media\Internal\Library\Thumbnails;
use Quire\Media\Internal\Library\Usage;
use Quire\Settings\Settings;
use Quire\Storage\ObjectStore;
use Quire\Storage\StoredObject;

/**
 * What the library's grid shows of a file: its picture, when it's small enough to load many of, how many
 * places use it, and whether its description is missing.
 *
 * @internal
 */
final readonly class Cards
{
    /** An image without a small version is shown itself up to this size; larger ones as a plain tile */
    private const int SHOWN_ITSELF = 1_048_576;

    public function __construct(
        private ObjectStore $objects,
        private Usage $usage,
        private Settings $settings,
    ) {
    }

    /**
     * @param array<string, LibraryFile> $files
     *
     * @return array<string, array{id: string, name: string, kind: string, size: int, width: ?int, height: ?int, picture: ?string, url: ?string, places: int, no_alt: bool, unsized: bool}>
     */
    public function of(array $files, bool $counted = true): array
    {
        $counts = $counted ? $this->usage->counts($files) : [];
        $locale = $this->settings->getString('site.locale');
        $objects = $this->objects->findMany(array_merge(...array_map(static fn (LibraryFile $file): array => [$file->id, ...null === $file->thumbnailId ? [] : [$file->thumbnailId]], array_values($files))));

        return array_map(function (LibraryFile $file) use ($counts, $locale, $objects): array {
            $url = $this->url($objects[$file->id] ?? null);

            return [
                'id' => $file->id,
                'name' => $file->name,
                'kind' => strtoupper(FileField::TYPES['image'][$file->type] ?? FileField::TYPES['pdf'][$file->type] ?? ''),
                'size' => $file->size,
                'width' => $file->width,
                'height' => $file->height,
                'picture' => null !== $file->thumbnailId ? $this->url($objects[$file->thumbnailId] ?? null) : ($file->size <= self::SHOWN_ITSELF ? $url : null),
                'url' => $url,
                'places' => $counts[$file->id] ?? 0,
                'no_alt' => null !== $file->width && !isset($file->alt[$locale]),
                // Large, and without a small version yet: a browser can make one
                'unsized' => null !== $file->width && null === $file->thumbnailId && !$file->isTrashed() && max($file->width, $file->height ?? 0) > Thumbnails::MAX_SIDE,
            ];
        }, $files);
    }

    /**
     * The address of a public image; none for a file that Quire delivers.
     */
    private function url(?StoredObject $object): ?string
    {
        return $object instanceof StoredObject && FileField::PUBLIC_DISK === $object->disk ? $this->objects->url($object) : null;
    }
}
