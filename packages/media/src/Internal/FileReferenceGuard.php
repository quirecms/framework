<?php

declare(strict_types=1);

namespace Quire\Media\Internal;

use Quire\Content\Field\FieldDefinition;
use Quire\Content\Field\WrittenValueGuardInterface;
use Quire\Media\FileField;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A file field's value names only a file the item already uses, or that the person uploaded just now:
 * an ID copied from another item can't attach that item's file. Checked by every writer for writes
 * made on someone's behalf.
 *
 * @internal
 */
final readonly class FileReferenceGuard implements WrittenValueGuardInterface
{
    public function __construct(
        private Uploads $uploads,
        private TranslatorInterface $translator,
    ) {
    }

    public function fieldType(): string
    {
        return FileField::class;
    }

    public function refusal(FieldDefinition $field, mixed $new, mixed $current, ?string $contentId, string $actorId): ?string
    {
        $type = new FileField();
        $kept = null === $current ? [] : $type->objectIds($current, $field);

        foreach (array_diff($type->objectIds($new, $field), $kept) as $objectId) {
            if (!$this->uploads->mayReference($objectId, $contentId, $actorId)) {
                return $this->translator->trans('Choose the file again: this one can\'t be used here.', [], 'quire-media');
            }
        }

        return null;
    }
}
