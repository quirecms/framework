<?php

declare(strict_types=1);

namespace Quire\Content\Internal;

use Doctrine\DBAL\Connection;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Field\HoldsStorageObjectsInterface;
use Quire\Content\Type\ContentTypeDefinition;

/**
 * Keeps quire.content_object in step with the fields of items, revisions and pending changes, inside the
 * transaction that writes them: a crash between the two can't leave a used file unrecorded.
 *
 * @internal
 */
final readonly class ContentObjects
{
    public const string ITEM = 'content_id';

    public const string REVISION = 'revision_id';

    public const string PENDING = 'pending_revision_id';

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Records the objects that the owner's fields name, replacing what was recorded for it.
     *
     * @param self::ITEM|self::REVISION|self::PENDING $owner
     * @param array<string, mixed>                    $fields
     */
    public function sync(string $owner, string $id, ContentTypeDefinition $type, array $fields): void
    {
        $rows = $this->rows($type, $fields);

        if (self::REVISION === $owner && [] === $rows) {
            return; // a new revision has nothing recorded yet
        }

        $this->connection->executeStatement(\sprintf('DELETE FROM quire.content_object WHERE %s = ?', $owner), [$id]);

        if ([] === $rows) {
            return;
        }

        $this->connection->executeStatement(
            \sprintf('INSERT INTO quire.content_object (%s, field, object_id)
                      SELECT ?, field, CAST(object AS uuid) FROM unnest(CAST(? AS text[]), CAST(? AS text[])) AS t(field, object)
                      ON CONFLICT DO NOTHING', $owner),
            [$id, $this->array(array_column($rows, 0)), $this->array(array_column($rows, 1))],
        );

        // In use again: the collector's next run may come only after they're released, and would find them
        // unused since the first time.
        $this->connection->executeStatement(
            'UPDATE quire.storage_object SET unused_since = NULL WHERE id = ANY(CAST(? AS uuid[])) AND unused_since IS NOT NULL',
            [$this->array(array_column($rows, 1))],
        );
    }

    /**
     * Why the objects that the fields name can't be referred to: IDs that aren't object IDs, or objects
     * that don't exist. Keyed by field name.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, string>
     */
    public function violations(ContentTypeDefinition $type, array $fields): array
    {
        $byField = [];

        foreach ($this->rows($type, $fields) as [$name, $objectId]) {
            $byField[$name][] = $objectId;
        }

        $violations = [];

        foreach ($byField as $name => $ids) {
            $valid = array_values(array_filter($ids, static fn (string $id): bool => 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id)));
            $found = [] === $valid ? 0 : $this->connection->fetchOne(
                'SELECT count(*) FROM quire.storage_object WHERE id = ANY(CAST(? AS uuid[]))',
                [$this->array(array_values(array_unique($valid)))],
            );
            $found = is_numeric($found) ? (int) $found : 0;

            if (\count($valid) !== \count($ids) || $found !== \count(array_unique($valid))) {
                $violations['fields.'.$name] = 'The file doesn\'t exist.';
            }
        }

        return $violations;
    }

    /**
     * The fields of a revision that name an object the revision has no claim to any more: the file was
     * deleted, though its bytes may be there until the collector runs. A recorded claim always has its
     * object: the database refuses to delete one that's referred to.
     *
     * @param array<string, mixed> $fields The revision's
     *
     * @return list<string>
     */
    public function released(ContentTypeDefinition $type, string $revisionId, array $fields): array
    {
        $rows = $this->rows($type, $fields);

        if ([] === $rows) {
            return [];
        }

        $claimed = $this->connection->fetchFirstColumn('SELECT object_id FROM quire.content_object WHERE revision_id = ?', [$revisionId]);

        return array_values(array_unique(array_column(array_filter($rows, static fn (array $row): bool => !\in_array($row[1], $claimed, true)), 0)));
    }

    /**
     * The objects that the fields name.
     *
     * @param array<string, mixed> $fields
     *
     * @return list<string>
     */
    public function objectIds(ContentTypeDefinition $type, array $fields): array
    {
        return array_values(array_unique(array_column($this->rows($type, $fields), 1)));
    }

    /**
     * Whether the type has fields that hold stored objects.
     */
    public function holdsObjects(ContentTypeDefinition $type): bool
    {
        return [] !== $this->fields($type);
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return list<array{string, string}> Field and object ID
     */
    private function rows(ContentTypeDefinition $type, array $fields): array
    {
        $rows = [];

        foreach ($this->fields($type) as $name => [$field, $implementation]) {
            if (null === ($fields[$name] ?? null)) {
                continue;
            }

            foreach ($implementation->objectIds($fields[$name], $field) as $objectId) {
                $rows[] = [$name, $objectId];
            }
        }

        return $rows;
    }

    /**
     * The type's fields that hold stored objects.
     *
     * @return array<string, array{FieldDefinition, HoldsStorageObjectsInterface}>
     */
    public function fields(ContentTypeDefinition $type): array
    {
        $fields = [];

        foreach ($type->fields as $name => $field) {
            $implementation = $field->implementation();

            if ($implementation instanceof HoldsStorageObjectsInterface) {
                $fields[$name] = [$field, $implementation];
            }
        }

        return $fields;
    }

    /**
     * @param list<string> $values
     */
    private function array(array $values): string
    {
        return '{'.implode(',', array_map(static fn (string $value): string => '"'.addcslashes($value, '"\\').'"', $values)).'}';
    }
}
