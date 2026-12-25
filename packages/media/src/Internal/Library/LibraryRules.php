<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

use Quire\Content\Field\FieldDefinition;
use Quire\Media\FileField;

/**
 * Which fields share files with the library, and which files a field takes from it.
 *
 * The field decides, not the disk its files are on: every PDF is on the private disk, also one for everyone.
 *
 * @internal
 */
final class LibraryRules
{
    /**
     * Whether everyone who may see the item may have the field's file: it isn't private, and declares no
     * "withheld", whatever its item says now. Only such a field gives files to the library or takes them.
     */
    public static function isOpen(FieldDefinition $field): bool
    {
        return !FileField::isPrivate($field) && false === $field->withheld;
    }

    /**
     * Whether the field's files may be added to the library.
     */
    public static function gives(FieldDefinition $field): bool
    {
        return self::isOpen($field) && false !== ($field->options[FileField::LIBRARY] ?? true);
    }

    /**
     * Why the field doesn't take a file of the library, in a sentence; null when it does.
     */
    public static function refusal(FieldDefinition $field, string $type, int $size, string $disk): ?string
    {
        $most = $field->options[FileField::MAX_SIZE] ?? null;

        return match (true) {
            !self::isOpen($field) => 'Files in this field aren\'t for everyone, so it takes none from the library.',
            !\in_array($type, FileField::acceptedTypes($field), true) || $disk !== FileField::disk($field, $type) => \sprintf('Only %s may be used here.', implode(' and ', FileField::kinds($field))),
            \is_int($most) && $size > $most * 1_048_576 => \sprintf('Files here can be at most %d MB.', $most),
            default => null,
        };
    }
}
