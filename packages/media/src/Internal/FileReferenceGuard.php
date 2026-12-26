<?php

declare(strict_types=1);

namespace Quire\Media\Internal;

use Quire\Content\ContentFiles;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Field\WrittenValueGuardInterface;
use Quire\Media\FileField;
use Quire\Media\Internal\Library\LibraryFile;
use Quire\Media\Internal\Library\LibraryFiles;
use Quire\Media\Internal\Library\LibraryRules;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A file field's value names only a file the item already uses, one the person uploaded just now, or one
 * in the library that the field may take: an ID copied from another item can't attach that item's file.
 * Checked by every writer for writes made on someone's behalf.
 *
 * Whichever it is, a file that's in the library has its row there locked until the save commits. So a
 * deletion at the same moment either sees the new use and is refused, or came first and is seen here.
 *
 * @internal
 */
final readonly class FileReferenceGuard implements WrittenValueGuardInterface
{
    public function __construct(
        private Uploads $uploads,
        private ContentFiles $content,
        private LibraryFiles $library,
        private TranslatorInterface $translator,
    ) {
    }

    public function fieldType(): string
    {
        return FileField::class;
    }

    public function prepare(array $values): void
    {
        $type = new FileField();
        $this->library->findMany(array_merge(...array_map(static fn (array $value): array => $type->objectIds($value[1], $value[0]), $values)), LibraryFiles::SHARED);
    }

    public function refusal(FieldDefinition $field, mixed $new, mixed $current, ?string $contentId, string $actorId): ?string
    {
        $type = new FileField();
        $kept = null === $current ? [] : $type->objectIds($current, $field);

        foreach (array_diff($type->objectIds($new, $field), $kept) as $objectId) {
            $file = $this->library->find($objectId);

            if ($this->mayUse($objectId, $file, $field, $contentId, $actorId)) {
                continue;
            }

            return $file instanceof LibraryFile && $file->isTrashed() && LibraryRules::isOpen($field)
                ? $this->translator->trans('“{file}” isn\'t in the library any more. Choose another file.', ['file' => $file->name], 'quire-media')
                : $this->translator->trans('Choose the file again: this one can\'t be used here.', [], 'quire-media');
        }

        return null;
    }

    private function mayUse(string $objectId, ?LibraryFile $file, FieldDefinition $field, ?string $contentId, string $actorId): bool
    {
        // The item's own file, also from the library's trash: it leaves the trash once this is saved
        if (null !== $contentId && $this->content->isUsedBy($objectId, $contentId)) {
            return true;
        }

        $uploadedAt = $this->uploads->uploadedAt($objectId, $actorId);

        // Uploaded again after it was deleted from the library: a new upload like any other. In the same
        // second, which came first isn't known, so it counts as deleted
        if ($uploadedAt instanceof \DateTimeImmutable && (!$file instanceof LibraryFile || !$file->isTrashed() || $uploadedAt > $file->trashedAt)) {
            return true;
        }

        return $file instanceof LibraryFile && !$file->isTrashed() && null === LibraryRules::refusal($field, $file->type, $file->size, $file->disk);
    }
}
