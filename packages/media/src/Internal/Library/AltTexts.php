<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

use Quire\Content\Content;
use Quire\Content\ContentFiles;
use Quire\Content\ContentRepository;
use Quire\Content\File\FileUse;
use Quire\Content\Revision\PendingRevisionRepository;

/**
 * Which places show the library's description of an image, because they have none of their own.
 *
 * @internal
 */
final readonly class AltTexts
{
    public function __construct(
        private ContentFiles $files,
        private ContentRepository $content,
        private PendingRevisionRepository $pending,
    ) {
    }

    /**
     * The places that would have no description if the library had none in this language.
     *
     * @return list<FileUse>
     */
    public function relyingOn(string $id, string $locale): array
    {
        $uses = $this->files->uses([$id])[$id] ?? [];
        $items = $this->content->findMany(array_values(array_unique(array_map(static fn (FileUse $use): string => $use->contentId, $uses))));

        return array_values(array_filter($uses, function (FileUse $use) use ($items, $locale): bool {
            $item = $items[$use->contentId] ?? null;

            if (!$item instanceof Content || $item->locale !== $locale) {
                return false;
            }

            $fields = null === $use->pendingRevisionId ? $item->fields : $this->pending->find($use->pendingRevisionId)->proposed->fields ?? [];
            $value = $fields[substr($use->property, \strlen('fields.'))] ?? null;

            return \is_array($value) && !\array_key_exists('alt', $value);
        }));
    }
}
