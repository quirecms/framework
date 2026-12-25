<?php

declare(strict_types=1);

namespace Quire\Content\Field;

/**
 * A field type whose values refer to stored files ({@see \Quire\Storage\StoredObject}), e.g. an
 * attachment or an image.
 *
 * Quire records the objects a value names in the same transaction that saves the item, its revisions
 * and its pending changes, so the storage collector never deletes a file that content, a kept revision
 * or a change waiting to be published still uses. Saving a value that names an object that doesn't
 * exist fails.
 *
 *     final class AttachmentField extends AbstractFieldType implements HoldsStorageObjectsInterface
 *     {
 *         public function objectIds(mixed $value, FieldDefinition $field): array
 *         {
 *             return is_array($value) && is_string($value['id'] ?? null) ? [$value['id']] : [];
 *         }
 *     }
 *
 * A type that starts to implement this when content already has values of it must record them itself, in
 * quire.content_object, for items, kept revisions and pending changes: Quire records a value when it's
 * saved, and a revision whose file isn't recorded is restored without it.
 *
 * Who may refer to which object is the type's extension's to check, in a listener of the content
 * events: Quire checks only that the objects exist.
 *
 * @api
 */
interface HoldsStorageObjectsInterface
{
    /**
     * The IDs of the stored objects a (normalized, valid) value refers to; an empty list for none.
     *
     * @return list<string>
     */
    public function objectIds(mixed $value, FieldDefinition $field): array;
}
