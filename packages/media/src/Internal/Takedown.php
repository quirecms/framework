<?php

declare(strict_types=1);

namespace Quire\Media\Internal;

use Doctrine\DBAL\Connection;
use Psr\EventDispatcher\EventDispatcherInterface;
use Quire\Audit\AuditLog;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Event\ContentUpdated;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Storage\ObjectStore;
use Quire\Storage\StorageDisks;
use Quire\Storage\StoredObject;

/**
 * Removes a file now, wherever content uses it: its items, their kept revisions and their pending changes
 * lose the reference, and the file is deleted without waiting for the collector. For withdrawn consent
 * (a person's photo) or a copyright claim. Copies in browsers, CDNs and backups aren't Quire's to delete.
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
        private ContentRepository $content,
        private EventDispatcherInterface $dispatcher,
        private ContentTypeRegistry $types,
    ) {
    }

    /**
     * What a takedown would change: the items, revisions and pending changes that use the file.
     *
     * @return array{items: list<string>, revisions: int, pending: int}
     */
    public function uses(string $objectId): array
    {
        /** @var list<array{content_id: ?string, revision_id: ?string, pending_revision_id: ?string, item: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT o.content_id, o.revision_id, o.pending_revision_id, COALESCE(o.content_id, r.content_id, p.content_id) AS item
             FROM quire.content_object o
             LEFT JOIN quire.content_revision r ON r.id = o.revision_id
             LEFT JOIN quire.content_pending_revision p ON p.id = o.pending_revision_id
             WHERE o.object_id = ?',
            [$objectId],
        );

        return [
            'items' => array_values(array_unique(array_filter(array_column($rows, 'item'), is_string(...)))),
            'revisions' => \count(array_filter(array_column($rows, 'revision_id'), is_string(...))),
            'pending' => \count(array_filter(array_column($rows, 'pending_revision_id'), is_string(...))),
        ];
    }

    /**
     * @return array{items: list<string>, revisions: int, pending: int} What changed
     *
     * @throws \InvalidArgumentException when there's no such file
     */
    public function remove(string $objectId, string $reason): array
    {
        $object = 1 === preg_match('/^[0-9a-f-]{36}$/', $objectId) ? $this->objects->find($objectId) : null;

        if (!$object instanceof StoredObject) {
            throw new \InvalidArgumentException(\sprintf('No stored file has the ID "%s".', $objectId));
        }

        /** @var list<string> $changed Items whose own fields use it */
        $changed = $this->connection->fetchFirstColumn('SELECT DISTINCT content_id FROM quire.content_object WHERE object_id = ? AND content_id IS NOT NULL', [$object->id]);
        $before = array_filter(array_map($this->content->find(...), $changed));

        $uses = $this->connection->transactional(function () use ($object, $reason): array {
            $uses = $this->uses($object->id);
            /** @var list<array{content_id: ?string, revision_id: ?string, pending_revision_id: ?string, field: string, type: string}> $rows */
            $rows = $this->connection->fetchAllAssociative(
                'SELECT o.content_id, o.revision_id, o.pending_revision_id, o.field, c.type FROM quire.content_object o
                 JOIN quire.content c ON c.id = coalesce(o.content_id, (SELECT content_id FROM quire.content_revision WHERE id = o.revision_id), (SELECT content_id FROM quire.content_pending_revision WHERE id = o.pending_revision_id))
                 WHERE o.object_id = ?',
                [$object->id],
            );

            // The values go from the fields as they are, kept revisions and pending changes alike: history keeps no copy.
            foreach ($rows as $row) {
                [$table, $id] = match (true) {
                    null !== $row['content_id'] => ['quire.content', $row['content_id']],
                    null !== $row['revision_id'] => ['quire.content_revision', $row['revision_id']],
                    default => ['quire.content_pending_revision', (string) $row['pending_revision_id']],
                };
                // An item's version moves on, so an editor's form opened before gets a conflict instead of saving the file back.
                // Under every name of the field while it's renamed, so the file can't come back from an old one
                $this->connection->executeStatement(\sprintf('UPDATE %s SET fields = fields - CAST(? AS text[])%s WHERE id = ?', $table, 'quire.content' === $table ? ', version = version + 1' : ''), ['{'.implode(',', $this->names($row['type'], $row['field'])).'}', $id]);
            }

            $this->connection->executeStatement('DELETE FROM quire.content_object WHERE object_id = ?', [$object->id]);
            $this->connection->executeStatement('DELETE FROM quire.media_upload WHERE object_id = ?', [$object->id]);
            $this->connection->executeStatement('DELETE FROM quire.storage_object WHERE id = ?', [$object->id]);
            $this->audit->record(self::AUDIT_ACTION, 'storage_object', $object->id, null, [
                'reason' => $reason,
                'disk' => $object->disk,
                'items' => $uses['items'],
                'revisions' => $uses['revisions'],
                'pending' => $uses['pending'],
            ]);

            return $uses;
        });

        // After the commit: a file whose row is gone is only garbage, which the collector would delete anyway.
        $this->disks->get($object->disk)->files->delete($object->key);

        // What lists or caches items (the sitemap, the latest items) hears of the change, as from any save.
        foreach ($before as $item) {
            $after = $this->content->find($item->id);

            if ($after instanceof Content) {
                $this->dispatcher->dispatch(new ContentUpdated($item, $after));
            }
        }

        return $uses;
    }

    /**
     * The names a field's values may be stored under in items of the type.
     *
     * @return non-empty-list<string>
     */
    private function names(string $type, string $field): array
    {
        if ($this->types->has($type)) {
            foreach ($this->types->get($type)->fields as $definition) {
                if (\in_array($field, $definition->names(), true)) {
                    return $definition->names();
                }
            }
        }

        return [$field];
    }
}
