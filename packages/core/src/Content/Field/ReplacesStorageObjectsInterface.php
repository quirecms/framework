<?php

declare(strict_types=1);

namespace Quire\Content\Field;

use Quire\Content\File\NewFile;

/**
 * A field type that can put another stored file in the place of one its value names, so
 * {@see \Quire\Content\ContentFileWriter::replace()} can replace a file everywhere it's used. A file used in a
 * field whose type can't isn't replaced anywhere.
 *
 * @experimental
 */
interface ReplacesStorageObjectsInterface extends HoldsStorageObjectsInterface
{
    /**
     * Why the field doesn't take the file, in a sentence; null when it does.
     */
    public function refusesFile(FieldDefinition $field, NewFile $file): ?string;

    /**
     * The value with the file in the place of the object, and nothing else changed that isn't about the
     * old file (e.g. its size, or a description of it).
     */
    public function withFile(mixed $value, FieldDefinition $field, string $objectId, NewFile $file): mixed;
}
