<?php

declare(strict_types=1);

namespace Quire\Media\Internal;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Quire\Clock\Instant;
use Quire\Content\ContentFiles;
use Quire\Content\Field\FieldDefinition;
use Quire\Media\FileField;
use Quire\Media\Internal\Image\ImageCleaner;
use Quire\Media\Internal\Image\UnreadableImageException;
use Quire\Media\MediaSettings;
use Quire\Settings\Settings;
use Quire\Storage\ObjectStore;
use Quire\Storage\StoredObject;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Takes uploads for file fields: checks what a file is from its content, cleans images of their metadata,
 * stores it on the field's disk, and records who uploaded it. Each upload is stored in a transaction of
 * its own, so a save that then fails on something else keeps it, for the form to send again.
 *
 * @internal
 */
final readonly class Uploads
{
    /** Images larger than this many pixels are refused: browsers and CDNs would have to decode them */
    public const int MAX_PIXELS = 50_000_000;

    /** Nor may either side be longer than this */
    public const int MAX_SIDE = 12_000;

    /** Times as PostgreSQL reads them, with the offset */
    private const string SQL = 'Y-m-d H:i:s.uP';

    /** Grace days setting of core's storage collector: how long an upload may be used */
    private const string GRACE_SETTING = 'quire.storage.gc_grace_days';

    public function __construct(
        private Connection $connection,
        private ObjectStore $objects,
        private ContentFiles $content,
        private Settings $settings,
        private ClockInterface $clock,
        private ImageCleaner $cleaner = new ImageCleaner(),
    ) {
    }

    /**
     * Stores the file, and returns the field's value for it (without alt text).
     *
     * @return array{id: string, name: string, type: string, size: int, width?: int, height?: int}
     *
     * @throws UploadRefusedException
     */
    public function store(UploadedFile $file, FieldDefinition $field, ?string $userId): array
    {
        $limit = $this->limit($field);

        if (!$file->isValid()) {
            throw match ($file->getError()) {
                \UPLOAD_ERR_INI_SIZE, \UPLOAD_ERR_FORM_SIZE => new UploadRefusedException('The file is larger than {size} MB.', ['size' => intdiv($limit, 1_048_576)]),
                \UPLOAD_ERR_PARTIAL => new UploadRefusedException('The file didn\'t arrive completely. Try again.'),
                default => new UploadRefusedException('The file couldn\'t be received. Try again.'),
            };
        }

        if ($file->getSize() > $limit) {
            throw new UploadRefusedException('The file is larger than {size} MB.', ['size' => intdiv($limit, 1_048_576)]);
        }

        $bytes = (string) file_get_contents($file->getPathname());
        $type = $this->type($bytes);
        $accepted = FileField::acceptedTypes($field);

        if (!\in_array($type, $accepted, true)) {
            throw new UploadRefusedException(match (FileField::kinds($field)) {
                ['image'] => 'Only images (JPEG, PNG, WebP, GIF) can be uploaded here.', ['pdf'] => 'Only PDFs can be uploaded here.', default => 'Only images (JPEG, PNG, WebP, GIF) and PDFs can be uploaded here.',
            });
        }

        [$width, $height] = [null, null];

        if (isset(FileField::TYPES['image'][$type])) {
            [$width, $height] = $this->dimensions($bytes);

            try {
                $bytes = $this->cleaner->clean($bytes, $type);
            } catch (UnreadableImageException) {
                throw new UploadRefusedException('The image is damaged, or Quire can\'t read it. Save it again from an image editor, then upload it.');
            }
        }

        $name = self::fileName($file->getClientOriginalName(), FileField::TYPES['image'][$type] ?? FileField::TYPES['pdf'][$type] ?? 'bin');

        $object = $this->connection->transactional(function () use ($field, $type, $bytes, $userId, $name, $width, $height): StoredObject {
            $object = $this->objects->store(FileField::disk($field, $type), $bytes, $type);
            $this->connection->insert('quire.media_upload', [
                'object_id' => $object->id,
                'user_id' => $userId,
                'name' => $name,
                'width' => $width,
                'height' => $height,
                'uploaded_at' => $this->clock->now()->format(self::SQL),
            ]);

            return $object;
        });

        return [
            'id' => $object->id,
            'name' => $name,
            'type' => $type,
            'size' => $object->size,
            ...(null === $width ? [] : ['width' => $width, 'height' => $height]),
        ];
    }

    /**
     * Stores a file uploaded to the library itself, by the same rules as a field for everyone that takes
     * every kind.
     *
     * @return array{id: string, name: string, type: string, size: int, width?: int, height?: int}
     *
     * @throws UploadRefusedException
     */
    public function storeForLibrary(UploadedFile $file, ?string $userId): array
    {
        return $this->store($file, self::libraryField(), $userId);
    }

    /**
     * The largest file the library takes, in bytes.
     */
    public function libraryLimit(): int
    {
        return $this->limit(self::libraryField());
    }

    /**
     * The largest file the field takes, in bytes: its own limit, the site's, and what PHP accepts.
     */
    public function limit(FieldDefinition $field): int
    {
        $field = $field->options[FileField::MAX_SIZE] ?? FileField::LARGEST;
        $site = max(1, $this->settings->getInt(MediaSettings::MAX_UPLOAD_MB));
        $megabytes = min(\is_int($field) ? $field : FileField::LARGEST, $site);

        return min($megabytes * 1_048_576, $this->phpLimit());
    }

    /**
     * Whether someone may refer to an object in a field of the item: the item already uses it (its fields,
     * a kept revision or a pending change), or they uploaded it within the storage collector's grace period.
     *
     * Asked to show the file in the editor. What may be written is FileReferenceGuard's to say, for every
     * writer: it takes files of the library too.
     */
    public function mayReference(string $objectId, ?string $contentId, ?string $userId): bool
    {
        return (null !== $contentId && $this->content->isUsedBy($objectId, $contentId))
            || (null !== $userId && $this->uploadedAt($objectId, $userId) instanceof \DateTimeImmutable);
    }

    /**
     * When someone last uploaded the file, within the storage collector's grace period; null when they didn't.
     */
    public function uploadedAt(string $objectId, string $userId): ?\DateTimeImmutable
    {
        $at = $this->connection->fetchOne(
            'SELECT max(uploaded_at) FROM quire.media_upload WHERE object_id = ? AND user_id = ? AND uploaded_at >= ?',
            [$objectId, $userId, $this->since()->format(self::SQL)],
        );

        return \is_string($at) ? Instant::parse($at) : null;
    }

    /**
     * The field's value for an object someone may refer to (see {@see mayReference()}); null when it's
     * not a file the field takes.
     *
     * @return array{id: string, name: string, type: string, size: int, width?: int, height?: int}|null
     */
    public function value(string $objectId, FieldDefinition $field, string $name): ?array
    {
        $object = $this->objects->find($objectId);

        if (!$object instanceof StoredObject || !\in_array($object->mimeType, FileField::acceptedTypes($field), true) || $object->disk !== FileField::disk($field, $object->mimeType)) {
            return null;
        }

        $value = [
            'id' => $object->id,
            'name' => self::fileName($name, FileField::TYPES['image'][$object->mimeType] ?? FileField::TYPES['pdf'][$object->mimeType] ?? 'bin'),
            'type' => $object->mimeType,
            'size' => $object->size,
        ];

        if (isset(FileField::TYPES['image'][$object->mimeType])) {
            $stream = $this->objects->read($object);
            $head = \is_resource($stream) ? (string) fread($stream, 262_144) : '';
            [$value['width'], $value['height']] = $this->measured($head);
        }

        return $value;
    }

    /**
     * Forgets uploads older than the grace period: files no item uses are then collected.
     */
    public function prune(): int
    {
        return (int) $this->connection->executeStatement('DELETE FROM quire.media_upload WHERE uploaded_at < ?', [$this->since()->format(self::SQL)]);
    }

    /**
     * A file name that's safe to offer as a download's name: normalized, without control characters,
     * slashes or a leading dot, at most 200 characters, ending in the extension of what the file is.
     */
    public static function fileName(string $name, string $extension): string
    {
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($name, \Normalizer::FORM_C);
            $name = \is_string($normalized) ? $normalized : $name;
        }

        $name = (string) preg_replace('/[\p{C}\/\\\\:*?"<>|]+/u', '', mb_scrub($name, 'UTF-8'));
        $name = trim(ltrim(trim($name), '.'));
        $stem = (string) preg_replace('/\.[^.]*$/', '', $name);
        $stem = '' === trim($stem) ? 'file' : mb_substr(trim($stem), 0, 200 - \strlen($extension) - 1);

        return $stem.'.'.$extension;
    }

    private static function libraryField(): FieldDefinition
    {
        return new FieldDefinition('file', FileField::NAME, 'quire-media', options: [FileField::ACCEPT => array_keys(FileField::TYPES)], typeClass: FileField::class);
    }

    private function type(string $bytes): string
    {
        $type = new \finfo(\FILEINFO_MIME_TYPE)->buffer($bytes);

        return \is_string($type) ? $type : 'application/octet-stream';
    }

    /**
     * The image's width and height, or zeros when the bytes aren't one Quire can read.
     *
     * @return array{int<0, max>, int<0, max>}
     */
    private function measured(string $head): array
    {
        $size = '' === $head ? false : @getimagesizefromstring($head);

        return \is_array($size) ? [$size[0], $size[1]] : [0, 0];
    }

    /**
     * @return array{int, int}
     *
     * @throws UploadRefusedException
     */
    private function dimensions(string $bytes): array
    {
        $size = @getimagesizefromstring($bytes);

        if (!\is_array($size) || $size[0] < 1 || $size[1] < 1) {
            throw new UploadRefusedException('The image is damaged, or Quire can\'t read it. Save it again from an image editor, then upload it.');
        }

        if ($size[0] > self::MAX_SIDE || $size[1] > self::MAX_SIDE || $size[0] * $size[1] > self::MAX_PIXELS) {
            throw new UploadRefusedException('The image is too large: at most {pixels} megapixels, and {side} pixels on a side.', ['pixels' => intdiv(self::MAX_PIXELS, 1_000_000), 'side' => self::MAX_SIDE]);
        }

        return [$size[0], $size[1]];
    }

    private function since(): \DateTimeImmutable
    {
        return $this->clock->now()->modify(\sprintf('-%d days', max(1, $this->settings->getInt(self::GRACE_SETTING))));
    }

    private function phpLimit(): int
    {
        $limits = array_map(static function (string $value): int {
            $value = trim($value);
            $number = (int) $value;

            return match (strtolower(substr($value, -1))) {
                'g' => $number * 1_073_741_824,
                'm' => $number * 1_048_576,
                'k' => $number * 1024,
                default => $number,
            };
        }, [(string) \ini_get('upload_max_filesize'), (string) \ini_get('post_max_size')]);

        $limits = array_filter($limits, static fn (int $limit): bool => $limit > 0);

        return [] === $limits ? \PHP_INT_MAX : min($limits);
    }
}
