<?php

declare(strict_types=1);

namespace Quire\Storage\Internal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use League\Flysystem\FileAttributes;
use Psr\Clock\ClockInterface;
use Quire\Clock\Instant;
use Quire\Content\Internal\Row;
use Quire\Storage\ObjectStore;
use Quire\Storage\StorageDisks;

/**
 * Deletes stored objects that nothing references any more, and files that no object records.
 *
 * What references an object is read from PostgreSQL's catalog: every foreign key to
 * quire.storage_object(id), in core's tables and every extension's. So an extension's table counts as
 * soon as it has such a key, with nothing to register.
 *
 * An object is deleted once it has been unused for the grace period, which counts from the run that
 * first finds it unused: so a database restored from before it was released finds its file. The count
 * starts over when it's used again. Content and {@see ObjectStore::store()} see to that themselves; for
 * an extension's table the next run does, so a file it uses and releases between two runs keeps its
 * count. An object must also have been stored that long ago, and a file without an object written that
 * long ago, which covers uploads whose transaction is still open.
 *
 * Only the disks in use are collected. Objects on others, of a disabled extension or one removed with
 * Composer, are kept, rows and files: the extension finds them as it left them when it's back, and
 * backups still copy them.
 *
 * @internal
 */
final readonly class GarbageCollector
{
    /**
     * Held exclusively while collecting, and shared by backups: a backup's files can't be collected
     * between its database dump and its copies of them.
     */
    public const int BACKUP_LOCK = 0x7175697265676301;

    /** Files that {@see ObjectStore} writes: "ab/cd/<sha256>.<ext>", and partial writes next to them */
    private const string OBJECT_FILE = '#^[0-9a-f]{2}/[0-9a-f]{2}/[0-9a-f]{64}\.[a-z0-9]+(\.part-[0-9a-f]{12})?$#';

    public function __construct(
        private Connection $connection,
        private StorageDisks $disks,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param \DateTimeImmutable          $before Deletes what has been unused since then, or longer
     * @param bool                        $dryRun Changes nothing, the count of unused objects either
     * @param \Closure(string): void|null $log    Told about each object found unused and each deletion
     *
     * @return array{objects: int, files: int, kept: int} How many objects and files were (or, dry, would
     *                                                    be) deleted, and how many unused objects are
     *                                                    kept until the grace period is over
     */
    public function collect(\DateTimeImmutable $before, bool $dryRun = false, ?\Closure $log = null): array
    {
        $log ??= static function (string $message): void {};
        $this->connection->executeStatement('SELECT pg_advisory_lock(?)', [self::BACKUP_LOCK]);

        try {
            [$objects, $kept] = $this->unreferencedObjects($before, $dryRun, $log);

            return ['objects' => $objects, 'files' => $this->unrecordedFiles($before, $dryRun, $log), 'kept' => $kept];
        } finally {
            $this->connection->executeStatement('SELECT pg_advisory_unlock(?)', [self::BACKUP_LOCK]);
        }
    }

    /**
     * @param \Closure(string): void $log
     *
     * @return array{int, int} How many were deleted, and how many unused ones are kept for now
     */
    private function unreferencedObjects(\DateTimeImmutable $before, bool $dryRun, \Closure $log): array
    {
        $unreferenced = $this->unreferencedCondition();
        $disks = $this->disks->names();

        if ([] === $disks) {
            return [0, 0];
        }

        $disks = '{'.implode(',', array_map(static fn (string $name): string => '"'.$name.'"', $disks)).'}';
        $now = $this->clock->now()->format(Instant::SQL);
        $before = $before->format(Instant::SQL);

        if (!$dryRun) {
            $this->countUnused($unreferenced, $disks, $now, $log);
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT o.id, o.disk, o.key, o.unused_since IS NULL AS uncounted, o.stored_at < :before AND COALESCE(o.unused_since, :now) <= :before AS due
             FROM quire.storage_object o WHERE o.disk = ANY(:disks) AND '.$unreferenced.' ORDER BY o.stored_at',
            ['before' => $before, 'now' => $now, 'disks' => $disks],
        );
        $deleted = $kept = 0;

        foreach ($rows as $row) {
            $row = new Row($row);
            [$id, $disk, $key] = [$row->string('id'), $row->string('disk'), $row->string('key')];

            if (true !== $row->nullableBool('due')) {
                ++$kept;

                if ($dryRun && true === $row->nullableBool('uncounted')) {
                    $log(\sprintf('Unused, but not counted yet: %s:%s', $disk, $key));
                }

                continue;
            }

            if ($dryRun) {
                $log(\sprintf('Would delete %s:%s', $disk, $key));
                ++$deleted;

                continue;
            }

            // Under the object's lock, so a store() of the same content waits; and checked again, as
            // something may reference it by now (the foreign key would refuse the delete anyway).
            $lock = ObjectStore::lockKey($disk, $key);
            $this->connection->executeStatement('SELECT pg_advisory_lock(?)', [$lock]);

            try {
                $gone = $this->connection->executeStatement(
                    'DELETE FROM quire.storage_object o WHERE o.id = ? AND o.stored_at < ? AND o.unused_since <= ? AND '.$unreferenced,
                    [$id, $before, $before],
                );

                if (1 === $gone) {
                    $this->disks->get($disk)->files->delete($key);
                }
            } catch (DriverException $e) {
                // Referenced after all: 23001 for ON DELETE RESTRICT, 23503 for NO ACTION.
                if (!\in_array($e->getSQLState(), ['23001', '23503'], true)) {
                    throw $e;
                }

                $gone = 0;
            } finally {
                $this->connection->executeStatement('SELECT pg_advisory_unlock(?)', [$lock]);
            }

            if (1 === $gone) {
                $log(\sprintf('Deleted %s:%s', $disk, $key));
                ++$deleted;
            }
        }

        return [$deleted, $kept];
    }

    /**
     * Starts counting for objects found unused for the first time, and stops for those in use again.
     *
     * @param \Closure(string): void $log
     */
    private function countUnused(string $unreferenced, string $disks, string $now, \Closure $log): void
    {
        $found = $this->connection->fetchAllAssociative(
            'UPDATE quire.storage_object o SET unused_since = ? WHERE o.unused_since IS NULL AND o.disk = ANY(?) AND '.$unreferenced.' RETURNING o.disk, o.key',
            [$now, $disks],
        );

        foreach ($found as $row) {
            $row = new Row($row);
            $log(\sprintf('Found unused, counted from now: %s:%s', $row->string('disk'), $row->string('key')));
        }

        $this->connection->executeStatement('UPDATE quire.storage_object o SET unused_since = NULL WHERE o.unused_since IS NOT NULL AND NOT ('.$unreferenced.')');
    }

    /**
     * @param \Closure(string): void $log
     */
    private function unrecordedFiles(\DateTimeImmutable $before, bool $dryRun, \Closure $log): int
    {
        $deleted = 0;

        foreach ($this->disks->names() as $name) {
            $files = $this->disks->get($name)->files;

            foreach ($files->listContents('', true) as $item) {
                if (!$item instanceof FileAttributes || 1 !== preg_match(self::OBJECT_FILE, $item->path()) || ($item->lastModified() ?? \PHP_INT_MAX) >= $before->getTimestamp()) {
                    continue;
                }

                $key = (string) preg_replace('/\.part-[0-9a-f]{12}$/', '', $item->path());

                if ($key === $item->path() && false !== $this->connection->fetchOne('SELECT 1 FROM quire.storage_object WHERE disk = ? AND key = ?', [$name, $key])) {
                    continue;
                }

                if ($dryRun) {
                    $log(\sprintf('Would delete the unrecorded file %s:%s', $name, $item->path()));
                    ++$deleted;

                    continue;
                }

                $lock = ObjectStore::lockKey($name, $key);
                $this->connection->executeStatement('SELECT pg_advisory_lock(?)', [$lock]);

                try {
                    // A partial write is never recorded; a whole file may have been recorded meanwhile.
                    if ($key !== $item->path() || false === $this->connection->fetchOne('SELECT 1 FROM quire.storage_object WHERE disk = ? AND key = ?', [$name, $key])) {
                        $files->delete($item->path());
                        $log(\sprintf('Deleted the unrecorded file %s:%s', $name, $item->path()));
                        ++$deleted;
                    }
                } finally {
                    $this->connection->executeStatement('SELECT pg_advisory_unlock(?)', [$lock]);
                }
            }
        }

        return $deleted;
    }

    /**
     * "Nothing references o.id": a NOT EXISTS for each foreign key to quire.storage_object(id).
     */
    private function unreferencedCondition(): string
    {
        $references = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT quote_ident(n.nspname) || '.' || quote_ident(t.relname) AS "table", quote_ident(a.attname) AS "column"
            FROM pg_constraint c
            JOIN pg_class t ON t.oid = c.conrelid
            JOIN pg_namespace n ON n.oid = t.relnamespace
            JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = c.conkey[1]
            WHERE c.contype = 'f' AND c.confrelid = 'quire.storage_object'::regclass AND cardinality(c.conkey) = 1
            ORDER BY 1, 2
            SQL);

        $conditions = array_map(
            static fn (array $reference): string => \sprintf('NOT EXISTS (SELECT 1 FROM %s r WHERE r.%s = o.id)', new Row($reference)->string('table'), new Row($reference)->string('column')),
            $references,
        );

        return [] === $conditions ? 'TRUE' : implode(' AND ', $conditions);
    }
}
