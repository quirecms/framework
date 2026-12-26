<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

use Doctrine\DBAL\Connection;
use Quire\Clock\Instant;
use Quire\Media\FileField;

/**
 * Finds files in the library, and locks their rows.
 *
 * @internal
 */
final readonly class LibraryFiles
{
    /** Others may read the row and use the file, but not delete it */
    public const string SHARED = ' FOR SHARE OF f';

    /** Nobody else may use or change it */
    public const string EXCLUSIVE = ' FOR UPDATE OF f';

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @param self::SHARED|self::EXCLUSIVE|'' $lock Until the transaction ends. Rows of several files are locked
     *                                              in the order of their IDs, after the content's rows and before
     *                                              the file's in quire.storage_object
     */
    public function find(string $id, string $lock = ''): ?LibraryFile
    {
        return $this->findMany([$id], $lock)[$id] ?? null;
    }

    /**
     * @param list<string>                    $ids
     * @param self::SHARED|self::EXCLUSIVE|'' $lock
     *
     * @return array<string, LibraryFile> By ID, those that are in it
     */
    public function findMany(array $ids, string $lock = ''): array
    {
        $ids = array_filter($ids, static fn (string $id): bool => 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id));

        if ([] === $ids) {
            return [];
        }

        $files = [];
        /** @var array{object_id: string, name: string, mime_type: string, size: int|string, disk: string, width: ?int, height: ?int, alt: string, thumbnail_id: ?string, added_by: ?string, added_at: string, trashed_at: ?string} $row */
        foreach ($this->connection->fetchAllAssociative(
            'SELECT f.object_id, f.name, o.mime_type, o.size, o.disk, f.width, f.height, f.alt, f.thumbnail_id, f.added_by, f.added_at, f.trashed_at
             FROM quire.media_file f JOIN quire.storage_object o ON o.id = f.object_id
             WHERE f.object_id = ANY(CAST(? AS uuid[])) ORDER BY f.object_id'.$lock,
            ['{'.implode(',', $ids).'}'],
        ) as $row) {
            /** @var array<string, string> $alt */
            $alt = json_decode($row['alt'], true, flags: \JSON_THROW_ON_ERROR);
            $files[$row['object_id']] = new LibraryFile($row['object_id'], $row['name'], $row['mime_type'], (int) $row['size'], $row['disk'], $row['width'], $row['height'], $alt, $row['thumbnail_id'], $row['added_by'], Instant::parse($row['added_at']), null === $row['trashed_at'] ? null : Instant::parse($row['trashed_at']));
        }

        return $files;
    }

    /**
     * Those of the stored objects that are public images and aren't in the library, nor in its trash.
     *
     * @param list<string> $ids
     *
     * @return list<string>
     */
    public function missing(array $ids): array
    {
        return [] === $ids ? [] : array_values(array_filter($this->connection->fetchFirstColumn(
            'SELECT o.id FROM quire.storage_object o LEFT JOIN quire.media_file f ON f.object_id = o.id
             WHERE o.id = ANY(CAST(? AS uuid[])) AND o.disk = ? AND f.object_id IS NULL ORDER BY o.id',
            ['{'.implode(',', $ids).'}', FileField::PUBLIC_DISK],
        ), \is_string(...)));
    }

    /**
     * The library's description of an image in a language, for a use that has none of its own.
     */
    public function alt(string $id, string $locale): ?string
    {
        return $this->find($id)->alt[$locale] ?? null;
    }

    /**
     * @return list<string> Files in the trash since before the time, the longest first
     */
    public function trashedBefore(\DateTimeImmutable $time): array
    {
        return array_values(array_filter($this->connection->fetchFirstColumn('SELECT object_id FROM quire.media_file WHERE trashed_at < ? ORDER BY trashed_at, object_id', [$time->format(Instant::SQL)]), \is_string(...)));
    }
}
