<?php

declare(strict_types=1);

namespace Quire\Content;

use Doctrine\DBAL\Connection;
use Quire\Content\File\FileReferences;
use Quire\Content\File\FileUse;
use Quire\Content\Internal\ContentObjects;
use Quire\Content\Internal\RevisionFields;
use Quire\Content\Internal\Row;
use Quire\Content\Revision\PendingRevision;
use Quire\Content\Revision\Revision;
use Quire\Content\Revision\Snapshot;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Storage\StoredObject;

/**
 * Which content uses a stored file, for an extension that keeps files several items may use.
 *
 * A file is **in use** while a field of an item, or of changes to one that aren't published yet, names it,
 * also when the item is in the trash. Kept revisions aren't counted: they hold on to a file until
 * {@see ContentFileWriter::release()}, and are restored without it afterwards.
 *
 * @experimental
 */
final readonly class ContentFiles
{
    public function __construct(
        private Connection $connection,
        private ContentRepository $content,
        private ContentTypeRegistry $types,
        private ContentObjects $objects,
        private RevisionFields $revisionFields,
    ) {
    }

    /**
     * Where files are used, for all of them in one query.
     *
     * @param list<string> $objectIds
     *
     * @return array<string, list<FileUse>> By object ID; empty lists for files nothing uses
     */
    public function uses(array $objectIds): array
    {
        $objectIds = array_values(array_filter($objectIds, Row::isUuid(...)));
        $uses = array_fill_keys($objectIds, []);

        $rows = [] === $objectIds ? [] : $this->connection->fetchAllAssociative(
            'SELECT o.object_id, c.id AS content_id, o.pending_revision_id, o.field, c.deleted_at IS NOT NULL AS trashed
             FROM quire.content_object o
             LEFT JOIN quire.content_pending_revision p ON p.id = o.pending_revision_id
             JOIN quire.content c ON c.id = COALESCE(o.content_id, p.content_id)
             WHERE o.object_id = ANY(CAST(? AS uuid[])) AND o.revision_id IS NULL
             ORDER BY c.id, o.pending_revision_id NULLS FIRST, o.field',
            ['{'.implode(',', $objectIds).'}'],
        );

        foreach ($rows as $values) {
            $row = new Row($values);
            $uses[$row->string('object_id')][] = new FileUse($row->string('object_id'), $row->string('content_id'), 'fields.'.$row->string('field'), $row->nullableString('pending_revision_id'), true === $values['trashed']);
        }

        return $uses;
    }

    /**
     * Texts and fields with the file's address in them, e.g. an image pasted into a body: found by the hash
     * of its content, which its public address is named after. It reads all content, so ask before a
     * deletion, not in a list. A file delivered through Quire has no such address, and one in a menu, a
     * setting or a template isn't found.
     *
     * @return list<FileUse>
     */
    public function mentions(StoredObject $object): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT c.id AS content_id, NULL AS pending_revision_id, c.body, c.excerpt, c.fields, c.deleted_at IS NOT NULL AS trashed
             FROM quire.content c
             WHERE strpos(c.body, :hash) > 0 OR strpos(c.excerpt, :hash) > 0 OR strpos(CAST(c.fields AS text), :hash) > 0
             UNION ALL
             SELECT c.id, p.id, p.body, p.excerpt, p.fields, c.deleted_at IS NOT NULL
             FROM quire.content_pending_revision p JOIN quire.content c ON c.id = p.content_id
             WHERE strpos(p.body, :hash) > 0 OR strpos(p.excerpt, :hash) > 0 OR strpos(CAST(p.fields AS text), :hash) > 0
             ORDER BY 1, 2 NULLS FIRST',
            ['hash' => $object->sha256],
        );
        $mentions = [];

        foreach ($rows as $values) {
            $row = new Row($values);
            $texts = ['body' => $row->string('body'), 'excerpt' => $row->nullableString('excerpt') ?? ''];

            foreach ($row->jsonObject('fields') as $name => $value) {
                $texts['fields.'.$name] = json_encode($value, \JSON_THROW_ON_ERROR);
            }

            foreach ($texts as $property => $text) {
                if (str_contains($text, $object->sha256)) {
                    $mentions[] = new FileUse($object->id, $row->string('content_id'), $property, $row->nullableString('pending_revision_id'), true === $values['trashed']);
                }
            }
        }

        return $mentions;
    }

    /**
     * Those of the files that nothing uses: no field names them ({@see uses()}), and no text has their address
     * in it ({@see mentions()}). It reads all content once, however many files are asked about.
     *
     * @param list<string> $objectIds
     *
     * @return list<string> In the order given
     */
    public function unused(array $objectIds): array
    {
        $unused = array_keys(array_filter($this->uses($objectIds), static fn (array $uses): bool => [] === $uses));

        if ([] === $unused) {
            return [];
        }

        $hashes = $this->connection->fetchAllKeyValue('SELECT id, sha256 FROM quire.storage_object WHERE id = ANY(CAST(? AS uuid[]))', ['{'.implode(',', $unused).'}']);
        // Everything in the texts that could be a hash, rather than one search of all texts for each file
        $found = implode(' ', array_filter($this->connection->fetchFirstColumn(
            'SELECT DISTINCT m[1]
             FROM (
                 SELECT concat_ws(\' \', body, excerpt, CAST(fields AS text)) AS text FROM quire.content
                 UNION ALL
                 SELECT concat_ws(\' \', body, excerpt, CAST(fields AS text)) FROM quire.content_pending_revision
             ) t, regexp_matches(t.text, \'([0-9a-f]{64,})\', \'g\') m',
        ), \is_string(...)));

        return array_values(array_filter($unused, static fn (string $id): bool => !\is_string($hashes[$id] ?? null) || !str_contains($found, $hashes[$id])));
    }

    /**
     * The files that these fields of items name, without items in the trash and changes that aren't published.
     *
     * @param array<string, list<string>> $fields Field names by content type
     *
     * @return list<FileUse>
     */
    public function inFields(array $fields): array
    {
        $uses = [];

        foreach ($fields as $type => $names) {
            foreach ($this->connection->fetchAllAssociative(
                'SELECT o.object_id, o.content_id, o.field
                 FROM quire.content_object o JOIN quire.content c ON c.id = o.content_id
                 WHERE c.type = ? AND c.deleted_at IS NULL AND o.field = ANY(CAST(? AS text[]))
                 ORDER BY o.object_id, o.content_id, o.field',
                [$type, '{'.implode(',', $names).'}'],
            ) as $values) {
                $row = new Row($values);
                $uses[] = new FileUse($row->string('object_id'), $row->string('content_id'), 'fields.'.$row->string('field'));
            }
        }

        return $uses;
    }

    /**
     * Whether the item refers to the file: in its fields, a kept revision, or changes to it.
     */
    public function isUsedBy(string $objectId, string $contentId): bool
    {
        return Row::isUuid($objectId) && Row::isUuid($contentId) && false !== $this->connection->fetchOne(
            'SELECT 1 FROM quire.content_object o
             WHERE o.object_id = :object AND (
                 o.content_id = :item
                 OR o.revision_id IN (SELECT id FROM quire.content_revision WHERE content_id = :item)
                 OR o.pending_revision_id IN (SELECT id FROM quire.content_pending_revision WHERE content_id = :item)
             ) LIMIT 1',
            ['object' => $objectId, 'item' => $contentId],
        );
    }

    /**
     * The files that the fields of an item, or of changes to one, name.
     *
     * @return list<string> Object IDs
     */
    public function of(Content|PendingRevision $source): array
    {
        $type = $source instanceof Content ? $source->type : $this->content->get($source->contentId)->type;

        return $this->types->has($type) ? $this->objects->objectIds($this->types->get($type), Snapshot::of($source)->fields) : [];
    }

    /**
     * The revision's fields whose file was deleted since: they're empty when it's restored.
     *
     * @return array<string, string> Labels by field name
     */
    public function gone(Revision $revision): array
    {
        $item = $this->content->get($revision->contentId);

        return $this->types->has($item->type) ? $this->revisionFields->gone($this->types->get($item->type), $revision) : [];
    }

    /**
     * Everything that refers to the file, kept revisions included: what {@see ContentFileWriter::erase()}
     * would change.
     */
    public function references(string $objectId): FileReferences
    {
        return FileReferences::of(Row::isUuid($objectId) ? $this->rows($objectId) : []);
    }

    /**
     * Every reference to the file, kept revisions included.
     *
     * @internal
     *
     * @return list<array{content_id: ?string, revision_id: ?string, pending_revision_id: ?string, field: string, item: string, type: string}>
     */
    public function rows(string $objectId): array
    {
        return array_map(static function (array $values): array {
            $row = new Row($values);

            return [
                'content_id' => $row->nullableString('content_id'),
                'revision_id' => $row->nullableString('revision_id'),
                'pending_revision_id' => $row->nullableString('pending_revision_id'),
                'field' => $row->string('field'),
                'item' => $row->string('item'),
                'type' => $row->string('type'),
            ];
        }, $this->connection->fetchAllAssociative(
            'SELECT o.content_id, o.revision_id, o.pending_revision_id, o.field, c.id AS item, c.type
             FROM quire.content_object o
             LEFT JOIN quire.content_revision r ON r.id = o.revision_id
             LEFT JOIN quire.content_pending_revision p ON p.id = o.pending_revision_id
             JOIN quire.content c ON c.id = COALESCE(o.content_id, r.content_id, p.content_id)
             WHERE o.object_id = ?
             ORDER BY c.id, o.content_id, o.revision_id, o.pending_revision_id, o.field',
            [$objectId],
        ));
    }
}
