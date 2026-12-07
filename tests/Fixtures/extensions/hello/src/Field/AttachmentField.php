<?php

declare(strict_types=1);

namespace Quire\Fixtures\Hello\Field;

use Quire\Content\Field\AbstractFieldType;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Field\FieldStorage;
use Quire\Content\Field\HoldsStorageObjectsInterface;

/**
 * A stored file, as {"id": "<object id>"}: the smallest type that holds storage objects.
 */
final class AttachmentField extends AbstractFieldType implements HoldsStorageObjectsInterface
{
    public function storage(FieldDefinition $field): FieldStorage
    {
        return FieldStorage::Unindexed;
    }

    public function validate(mixed $value, FieldDefinition $field): ?string
    {
        return \is_array($value) && \is_string($value['id'] ?? null) && 1 === \count($value) ? null : 'Expected {"id": "<object id>"}.';
    }

    public function objectIds(mixed $value, FieldDefinition $field): array
    {
        return \is_array($value) && \is_string($value['id'] ?? null) ? [$value['id']] : [];
    }
}
