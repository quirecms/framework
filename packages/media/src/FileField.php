<?php

declare(strict_types=1);

namespace Quire\Media;

use Quire\Content\Field\AbstractFieldType;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Field\FieldStorage;
use Quire\Content\Field\ReplacesStorageObjectsInterface;
use Quire\Content\File\NewFile;
use Quire\Media\Internal\Library\LibraryRules;

/**
 * A stored file: an image or a PDF, uploaded in the editor.
 *
 *     Extend\ContentType::existing('publication')
 *         ->field('pdf', 'quire-media.file', options: ['accept' => ['pdf'], 'private' => true, 'maxSize' => 25])
 *         ->field('cover', 'quire-media.file', options: ['accept' => ['image']]);
 *
 * Its value is {"id", "name", "type", "size"}, with "width" and "height" for images and their "alt" text
 * ("" for a decorative image). Only images that aren't private have a public URL; every other file is
 * delivered through Quire, to those who may see the item.
 *
 * @api
 */
final class FileField extends AbstractFieldType implements ReplacesStorageObjectsInterface
{
    public const string NAME = 'quire-media.file';

    /** Option: what may be uploaded, any of "image" and "pdf" */
    public const string ACCEPT = 'accept';

    /** Option: whether only those who may edit the item get the file */
    public const string PRIVATE = 'private';

    /** Option: the largest file, in megabytes (MB), at most the site's limit */
    public const string MAX_SIZE = 'maxSize';

    /**
     * Option: false keeps the field's files out of the library. Files of private fields, and of fields that
     * may withhold them, never go there.
     *
     * @experimental
     */
    public const string LIBRARY = 'library';

    /** The disk of images for everyone */
    public const string PUBLIC_DISK = 'quire-media';

    /** The disk of every other file, delivered by Quire */
    public const string PRIVATE_DISK = 'quire-media-private';

    /** The types each kind accepts, detected from the file's content */
    public const array TYPES = [
        'image' => ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'],
        'pdf' => ['application/pdf' => 'pdf'],
    ];

    /** The largest maxSize a field may declare, in MB */
    public const int LARGEST = 512;

    private const array KEYS = ['id', 'name', 'type', 'size', 'width', 'height', 'alt'];

    public function options(): array
    {
        return [self::ACCEPT, self::PRIVATE, self::MAX_SIZE, self::LIBRARY];
    }

    public function definitionError(FieldDefinition $field): ?string
    {
        $accept = $field->options[self::ACCEPT] ?? null;
        $maxSize = $field->options[self::MAX_SIZE] ?? null;

        return match (true) {
            !\is_array($accept) || [] === $accept || !array_is_list($accept) || [] !== array_diff(array_map(static fn (mixed $kind): string => \is_string($kind) ? $kind : '', $accept), array_keys(self::TYPES)) => 'Give "accept" as a list of what may be uploaded: "image", "pdf" or both.',
            !\is_bool($field->options[self::PRIVATE] ?? false) => 'Give "private" as true or false.',
            !\is_bool($field->options[self::LIBRARY] ?? true) => 'Give "library" as true or false.',
            null !== $maxSize && (!\is_int($maxSize) || $maxSize < 1 || $maxSize > self::LARGEST) => \sprintf('Give "maxSize" as a number of megabytes from 1 to %d.', self::LARGEST),
            null !== $field->default => 'File fields have no default value.',
            default => null,
        };
    }

    public function storage(FieldDefinition $field): FieldStorage
    {
        return FieldStorage::Unindexed;
    }

    public function validate(mixed $value, FieldDefinition $field): ?string
    {
        if (!\is_array($value) || [] !== array_diff(array_keys($value), self::KEYS)) {
            return 'Expected a stored file: {"id", "name", "type", "size"}.';
        }

        $isImage = \is_string($value['type'] ?? null) && isset(self::TYPES['image'][$value['type']]);

        return match (true) {
            !\is_string($value['id'] ?? null) || 1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value['id']) => 'Expected the ID of a stored file.',
            !\is_string($value['name'] ?? null) || '' === $value['name'] || mb_strlen($value['name']) > 200 => 'Expected the file\'s name, of up to 200 characters.',
            !\is_string($value['type'] ?? null) || !\in_array($value['type'], self::acceptedTypes($field), true) => \sprintf('Only %s may be uploaded here.', implode(' and ', self::kinds($field))),
            !\is_int($value['size'] ?? null) || $value['size'] < 0 => 'Expected the file\'s size in bytes.',
            $isImage && (!\is_int($value['width'] ?? null) || !\is_int($value['height'] ?? null)) => 'Expected the image\'s width and height.',
            !$isImage && (isset($value['width']) || isset($value['height']) || isset($value['alt'])) => 'Only images have a width, a height and alt text.',
            isset($value['alt']) && (!\is_string($value['alt']) || mb_strlen($value['alt']) > 1000) => 'Expected alt text of up to 1000 characters.',
            default => null,
        };
    }

    public function objectIds(mixed $value, FieldDefinition $field): array
    {
        return \is_array($value) && \is_string($value['id'] ?? null) ? [$value['id']] : [];
    }

    public function refusesFile(FieldDefinition $field, NewFile $file): ?string
    {
        return LibraryRules::refusal($field, $file->object->mimeType, $file->object->size, $file->object->disk);
    }

    /**
     * A text about the old image isn't about the new one, so it goes, and the library's applies; that an
     * image is decorative is about its place, so it stays.
     */
    public function withFile(mixed $value, FieldDefinition $field, string $objectId, NewFile $file): mixed
    {
        $isImage = isset(self::TYPES['image'][$file->object->mimeType]);

        return [
            'id' => $file->object->id,
            'name' => $file->name,
            'type' => $file->object->mimeType,
            'size' => $file->object->size,
            ...$isImage ? ['width' => $file->width ?? 0, 'height' => $file->height ?? 0] : [],
            ...$isImage && \is_array($value) && '' === ($value['alt'] ?? null) ? ['alt' => ''] : [],
        ];
    }

    public function widget(FieldDefinition $field): string
    {
        return self::NAME;
    }

    /**
     * The types the field accepts, e.g. ["application/pdf"].
     *
     * @return list<string>
     */
    public static function acceptedTypes(FieldDefinition $field): array
    {
        return array_merge(...array_map(static fn (string $kind): array => array_keys(self::TYPES[$kind]), self::kinds($field)));
    }

    /**
     * @return list<string> Of "image" and "pdf"
     */
    public static function kinds(FieldDefinition $field): array
    {
        $accept = $field->options[self::ACCEPT] ?? [];

        $accept = \is_array($accept) ? array_filter($accept, \is_string(...)) : [];

        return array_values(array_intersect(array_keys(self::TYPES), $accept));
    }

    public static function isPrivate(FieldDefinition $field): bool
    {
        return true === ($field->options[self::PRIVATE] ?? false);
    }

    /**
     * Where a file of this type is stored for the field: images that aren't private on the public disk,
     * everything else on the private one, so Quire decides who gets it.
     */
    public static function disk(FieldDefinition $field, string $type): string
    {
        return isset(self::TYPES['image'][$type]) && !self::isPrivate($field) ? self::PUBLIC_DISK : self::PRIVATE_DISK;
    }
}
