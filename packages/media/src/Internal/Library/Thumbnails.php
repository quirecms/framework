<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

use Doctrine\DBAL\Connection;
use Quire\Media\FileField;
use Quire\Media\Internal\Image\ImageCleaner;
use Quire\Media\Internal\Image\UnreadableImageException;
use Quire\Media\Internal\UploadRefusedException;
use Quire\Storage\ObjectStore;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Small versions of the library's images, for its grid. The browser of whoever uploads an image, or manages
 * the library, makes it: Quire never decodes an image. So it's an upload like any other, checked by its
 * content, and nothing says that it shows the same picture. It's seen in the admin only.
 *
 * @internal
 */
final readonly class Thumbnails
{
    /** Neither side is longer */
    public const int MAX_SIDE = 512;

    public const int MAX_BYTES = 204_800;

    private const array TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private Connection $connection,
        private LibraryFiles $files,
        private ObjectStore $objects,
        private ImageCleaner $cleaner = new ImageCleaner(),
    ) {
    }

    /**
     * Gives an image of the library its small version, unless it has one: one that's there is never changed.
     *
     * @return bool Whether it was taken
     *
     * @throws UploadRefusedException when it isn't a small image
     */
    public function give(string $id, UploadedFile $upload): bool
    {
        [$bytes, $type] = $this->checked($upload);

        return $this->connection->transactional(function () use ($id, $bytes, $type): bool {
            // The library's row before the stored object's, as everywhere (see Library)
            $file = $this->files->find($id, LibraryFiles::EXCLUSIVE);

            if (!$file instanceof LibraryFile || $file->isTrashed() || null === $file->width || null !== $file->thumbnailId || FileField::PUBLIC_DISK !== $file->disk) {
                return false;
            }

            $object = $this->objects->store(FileField::PUBLIC_DISK, $bytes, $type);

            return $object->id !== $file->id && 1 === $this->connection->executeStatement('UPDATE quire.media_file SET thumbnail_id = ? WHERE object_id = ?', [$object->id, $file->id]);
        });
    }

    /**
     * @return array{string, string} The image without its metadata, and its type
     *
     * @throws UploadRefusedException
     */
    private function checked(UploadedFile $upload): array
    {
        if (!$upload->isValid() || $upload->getSize() > self::MAX_BYTES) {
            throw $this->refused();
        }

        $bytes = (string) file_get_contents($upload->getPathname());
        $type = new \finfo(\FILEINFO_MIME_TYPE)->buffer($bytes);
        $size = @getimagesizefromstring($bytes);

        if (!\is_string($type) || !\in_array($type, self::TYPES, true) || !\is_array($size) || min($size[0], $size[1]) < 1 || max($size[0], $size[1]) > self::MAX_SIDE) {
            throw $this->refused();
        }

        try {
            return [$this->cleaner->clean($bytes, $type), $type];
        } catch (UnreadableImageException) {
            throw $this->refused();
        }
    }

    private function refused(): UploadRefusedException
    {
        return new UploadRefusedException('The small version of the image can\'t be used.');
    }
}
