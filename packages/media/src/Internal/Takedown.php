<?php

declare(strict_types=1);

namespace Quire\Media\Internal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Quire\Audit\AuditLog;
use Quire\Content\ContentFiles;
use Quire\Content\ContentFileWriter;
use Quire\Content\File\FileReferences;
use Quire\Content\File\FileUse;
use Quire\Storage\ObjectStore;
use Quire\Storage\StorageDisks;
use Quire\Storage\StoredObject;

/**
 * Removes a file now, wherever it's used: items, their kept revisions and their pending changes lose the
 * reference, it leaves the library, and it's deleted without waiting for the collector. For withdrawn
 * consent (a person's photo) or a copyright claim. Copies in browsers, CDNs and backups aren't Quire's to
 * delete.
 *
 * @internal
 */
final readonly class Takedown
{
    public const string AUDIT_ACTION = 'quire-media.takedown';

    public function __construct(
        private Connection $connection,
        private ObjectStore $objects,
        private StorageDisks $disks,
        private AuditLog $audit,
        private ContentFiles $files,
        private ContentFileWriter $content,
    ) {
    }

    /**
     * What a takedown would change: the items, revisions and pending changes that use the file.
     */
    public function uses(string $objectId): FileReferences
    {
        return $this->files->references($objectId);
    }

    /**
     * Texts that have the file's address in them. A takedown leaves them as they are, with an address that
     * leads nowhere.
     *
     * @return list<FileUse>
     */
    public function mentions(string $objectId): array
    {
        $object = $this->objects->find($objectId);

        return $object instanceof StoredObject ? $this->files->mentions($object) : [];
    }

    /**
     * @return array{uses: FileReferences, thumbnail: ?string} What changed, and the ID of the file's small
     *                                                         version when something else uses it too, so it's
     *                                                         still there
     *
     * @throws \InvalidArgumentException                                 when there's no such file
     * @throws \Quire\Content\File\Exception\FileInUseElsewhereException when others kept changing the items that use it
     */
    public function remove(string $objectId, string $reason): array
    {
        $object = $this->objects->find($objectId) ?? throw new \InvalidArgumentException(\sprintf('No stored file has the ID "%s".', $objectId));
        $thumbnail = null;
        $kept = null;

        try {
            $uses = $this->content->erase(
                $object->id,
                function () use ($object): void {
                    $this->connection->fetchFirstColumn('SELECT object_id FROM quire.media_file WHERE object_id = :id OR thumbnail_id = :id ORDER BY object_id FOR UPDATE', ['id' => $object->id]);
                },
                function (FileReferences $uses) use ($object, $reason, &$thumbnail, &$kept): void {
                    // This may be another attempt
                    $kept = null;
                    // It may be the small version of other files, or be in the library itself, or both
                    $this->connection->executeStatement('UPDATE quire.media_file SET thumbnail_id = NULL WHERE thumbnail_id = ?', [$object->id]);
                    $small = $this->connection->fetchOne('DELETE FROM quire.media_file WHERE object_id = ? RETURNING thumbnail_id', [$object->id]);
                    $thumbnail = \is_string($small) ? $this->objects->find($small) : null;
                    $this->connection->executeStatement('DELETE FROM quire.media_upload WHERE object_id = ?', [$object->id]);
                    $this->connection->executeStatement('DELETE FROM quire.storage_object WHERE id = ?', [$object->id]);

                    // Its small version shows the same picture: it goes too, unless something else refers to it
                    if ($thumbnail instanceof StoredObject && !$this->deleteUnused($thumbnail)) {
                        $kept = $thumbnail->id;
                        $thumbnail = null;
                    }

                    $this->audit->record(self::AUDIT_ACTION, 'storage_object', $object->id, null, [
                        'reason' => $reason,
                        'disk' => $object->disk,
                        'items' => $uses->items,
                        'revisions' => $uses->revisions,
                        'pending' => $uses->pending,
                        ...null === $kept ? [] : ['kept_thumbnail' => $kept],
                    ]);
                },
            );
        } finally {
            // After the commit, also when something that hears of it failed: what must go is gone either way.
            // A file whose row is still there wasn't taken down.
            foreach (array_filter([$object, $thumbnail]) as $deleted) {
                $this->deleteBytes($deleted);
            }
        }

        return ['uses' => $uses, 'thumbnail' => $kept];
    }

    /**
     * Deletes the file from its disk, unless a row has it. Someone may have uploaded the same file again since
     * the commit: that's another row for the same bytes. An upload holds the same lock until its row is
     * committed, so it's either seen here, or finds the bytes gone and writes them again.
     */
    private function deleteBytes(StoredObject $object): void
    {
        $lock = ObjectStore::lockKey($object->disk, $object->key);
        $this->connection->executeStatement('SELECT pg_advisory_lock(?)', [$lock]);

        try {
            if (false === $this->connection->fetchOne('SELECT 1 FROM quire.storage_object WHERE disk = ? AND key = ?', [$object->disk, $object->key])) {
                $this->disks->get($object->disk)->files->delete($object->key);
            }
        } finally {
            $this->connection->executeStatement('SELECT pg_advisory_unlock(?)', [$lock]);
        }
    }

    /**
     * Deletes the object's row, unless a foreign key refers to it, whichever table's.
     */
    private function deleteUnused(StoredObject $object): bool
    {
        try {
            $this->connection->transactional(fn (): int|string => $this->connection->executeStatement('DELETE FROM quire.storage_object WHERE id = ?', [$object->id]));

            return true;
        } catch (ForeignKeyConstraintViolationException) {
            return false;
        }
    }
}
