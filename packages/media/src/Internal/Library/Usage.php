<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

use Quire\Content\Action\ContentAccess;
use Quire\Content\Content;
use Quire\Content\ContentFiles;
use Quire\Content\ContentRepository;
use Quire\Content\File\FileUse;
use Quire\Content\Revision\PendingRevision;
use Quire\Content\Revision\PendingRevisionRepository;
use Quire\Content\Revision\ReviewState;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Storage\ObjectStore;
use Quire\Storage\StoredObject;
use Quire\Translation\Labels;

/**
 * Where a file of the library is used, as a person may know it: by title for items they may open, and a
 * number for the others.
 *
 * @internal
 */
final readonly class Usage
{
    public function __construct(
        private ContentFiles $files,
        private ContentRepository $content,
        private PendingRevisionRepository $pending,
        private ContentTypeRegistry $types,
        private ContentAccess $access,
        private ObjectStore $objects,
        private Labels $labels,
    ) {
    }

    /**
     * How many items have each of the files in a field, for a list of files. An address in a text isn't
     * looked for, which takes reading all content: {@see of()} does, for one file.
     *
     * @param array<string, LibraryFile> $files
     *
     * @return array<string, int> By file ID
     */
    public function counts(array $files): array
    {
        return array_map(self::items(...), $this->files->uses(array_keys($files)));
    }

    /**
     * @return array{places: list<array{title: string, type: string, id: string, field: string, trashed: bool, changes: bool}>, closed: int, total: int}
     *                                                                                                                                                   "total" counts items
     */
    public function of(LibraryFile $file): array
    {
        $object = $this->objects->find($file->id);
        $uses = [...$this->files->uses([$file->id])[$file->id] ?? [], ...$object instanceof StoredObject ? $this->files->mentions($object) : []];
        $items = $this->itemsOf($uses);
        $places = [];
        $closed = [];

        foreach ($uses as $use) {
            $item = $items[$use->contentId] ?? null;

            if (!$item instanceof Content || !$this->access->mayEdit($item)) {
                $closed[$use->contentId] = true;

                continue;
            }

            $field = $this->fieldLabel($item, $use);
            $places[$item->id.' '.$use->property.' '.(null === $use->pendingRevisionId ? '' : '1')] = [
                'title' => $item->title,
                'type' => $item->type,
                'id' => $item->id,
                'field' => $field,
                'trashed' => $use->trashed,
                'changes' => null !== $use->pendingRevisionId,
            ];
        }

        return ['places' => array_values($places), 'closed' => \count($closed), 'total' => self::items($uses)];
    }

    /**
     * What replacing the file with the other would do, to say before it's done.
     *
     * @return array{items: int, in_trash: int, approved: int, scheduled: int, without_alt: int}
     */
    public function replacing(LibraryFile $file, LibraryFile $with): array
    {
        $uses = $this->files->uses([$file->id])[$file->id] ?? [];
        $live = array_values(array_filter($uses, static fn (FileUse $use): bool => !$use->trashed));
        $items = $this->itemsOf($live);
        $said = ['items' => self::items($live), 'in_trash' => self::items(array_values(array_filter($uses, static fn (FileUse $use): bool => $use->trashed))), 'approved' => 0, 'scheduled' => 0, 'without_alt' => 0];
        $withoutAlt = [];

        foreach ($live as $use) {
            $pending = null === $use->pendingRevisionId ? null : $this->pending->find($use->pendingRevisionId);

            if ($pending instanceof PendingRevision) {
                $said['approved'] += ReviewState::Approved === $pending->state ? 1 : 0;
                $said['scheduled'] += $pending->publishAt instanceof \DateTimeImmutable ? 1 : 0;
            }

            $item = $items[$use->contentId] ?? null;
            $value = ($pending->proposed->fields ?? $item->fields ?? [])[substr($use->property, \strlen('fields.'))] ?? null;
            // A decorative image stays one; any other text was about the old image
            $decorative = \is_array($value) && '' === ($value['alt'] ?? null);

            if ($item instanceof Content && null !== $with->width && !$decorative && !isset($with->alt[$item->locale])) {
                $withoutAlt[$item->id] = true;
            }
        }

        return [...$said, 'without_alt' => \count($withoutAlt)];
    }

    /**
     * The languages an image needs a description in: those of the items that use it.
     *
     * @return list<string>
     */
    public function languages(LibraryFile $file): array
    {
        return array_values(array_unique(array_map(static fn (Content $item): string => $item->locale, $this->itemsOf($this->files->uses([$file->id])[$file->id] ?? []))));
    }

    /**
     * @param list<FileUse> $uses
     *
     * @return array<string, Content>
     */
    private function itemsOf(array $uses): array
    {
        return $this->content->findMany(array_values(array_unique(array_map(static fn (FileUse $use): string => $use->contentId, $uses))));
    }

    /**
     * @param list<FileUse> $uses
     */
    private static function items(array $uses): int
    {
        return \count(array_unique(array_map(static fn (FileUse $use): string => $use->contentId, $uses)));
    }

    /**
     * The field's label; "" for the item's text.
     */
    private function fieldLabel(Content $item, FileUse $use): string
    {
        if (!str_starts_with($use->property, 'fields.')) {
            return '';
        }

        $name = substr($use->property, \strlen('fields.'));
        $field = $this->types->has($item->type) ? $this->types->get($item->type)->field($name) : null;

        return null === $field?->label ? $name : $this->labels->owned($field->label, $field->owner);
    }
}
