<?php

declare(strict_types=1);

namespace Quire\Schema\Internal;

use Doctrine\DBAL\Connection;
use Quire\Schema\SchemaDataParticipantInterface;

/**
 * Core's places for a content type's field values: the items, their kept revisions, their pending changes
 * (and what those are based on), and the records of the files and items the values refer to.
 *
 * One place at a time, in a fixed order: a call works on the first place that still has rows.
 *
 * @internal
 */
final readonly class ContentFieldsParticipant implements SchemaDataParticipantInterface
{
    public const string KIND = 'content-type';

    private const string ITEMS = 'SELECT id FROM quire.content WHERE type = :type';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function count(string $kind, string $document, array $names): int
    {
        if (self::KIND !== $kind) {
            return 0;
        }

        $total = 0;

        foreach ($this->places() as $place) {
            $total += $this->countIn($place, $document, $names);
        }

        return $total;
    }

    public function rename(string $kind, string $document, array $from, string $to, int $limit): int
    {
        return $this->change($kind, $document, $from, $to, $limit);
    }

    public function purge(string $kind, string $document, array $names, int $limit): int
    {
        return $this->change($kind, $document, $names, null, $limit);
    }

    /**
     * @param list<string> $names
     */
    private function change(string $kind, string $document, array $names, ?string $to, int $limit): int
    {
        if (self::KIND !== $kind || [] === $names) {
            return 0;
        }

        foreach ($this->places() as $place) {
            if ($this->countIn($place, $document, $names) > 0) {
                return $this->changeIn($place, $document, $names, $to, $limit);
            }
        }

        return 0;
    }

    /**
     * @return list<string>
     */
    private function places(): array
    {
        return ['content', 'content_revision', 'content_pending_revision', 'content_pending_revision.base', 'content_object', 'content_relation'];
    }

    /**
     * @param list<string> $names
     */
    private function countIn(string $place, string $type, array $names): int
    {
        [$table, $where] = $this->rows($place);
        $count = $this->connection->fetchOne(\sprintf('SELECT count(*) FROM %s WHERE %s', $table, $where), ['type' => $type, 'names' => $this->array($names)]);

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * The table, and the condition for its rows that hold one of the names (:names) in items of the type (:type).
     *
     * @return array{string, string}
     */
    private function rows(string $place): array
    {
        $items = self::ITEMS;

        return match ($place) {
            'content' => ['quire.content', 'type = :type AND jsonb_exists_any(fields, CAST(:names AS text[]))'],
            'content_revision' => ['quire.content_revision', "content_id IN ({$items}) AND jsonb_exists_any(fields, CAST(:names AS text[]))"],
            'content_pending_revision' => ['quire.content_pending_revision', "content_id IN ({$items}) AND jsonb_exists_any(fields, CAST(:names AS text[]))"],
            'content_pending_revision.base' => ['quire.content_pending_revision', "content_id IN ({$items}) AND jsonb_exists_any(base -> 'fields', CAST(:names AS text[]))"],
            'content_object' => ['quire.content_object', "field = ANY(CAST(:names AS text[])) AND (content_id IN ({$items}) OR revision_id IN (SELECT id FROM quire.content_revision WHERE content_id IN ({$items})) OR pending_revision_id IN (SELECT id FROM quire.content_pending_revision WHERE content_id IN ({$items})))"],
            'content_relation' => ['quire.content_relation', "field = ANY(CAST(:names AS text[])) AND source_id IN ({$items})"],
            default => throw new \LogicException(\sprintf('No place "%s".', $place)),
        };
    }

    /**
     * @param list<string> $names Old names, or for a purge every name
     */
    private function changeIn(string $place, string $type, array $names, ?string $to, int $limit): int
    {
        [$table, $where] = $this->rows($place);
        $parameters = ['type' => $type, 'names' => $this->array($names), 'limit' => $limit];

        if (\in_array($place, ['content_object', 'content_relation'], true)) {
            if (null === $to) {
                return (int) $this->connection->executeStatement(\sprintf('WITH batch AS MATERIALIZED (SELECT ctid FROM %1$s WHERE %2$s LIMIT :limit) DELETE FROM %1$s WHERE ctid IN (SELECT ctid FROM batch)', $table, $where), $parameters);
            }

            // A row the new name already has is a duplicate: it goes, the others take the new name
            $key = 'content_object' === $place ? 'content_id, revision_id, pending_revision_id, object_id' : 'source_id, target_id';
            // MATERIALIZED: the planner may otherwise run the batch's query again, and change more rows than the limit
            $batch = \sprintf('WITH batch AS MATERIALIZED (SELECT ctid FROM %s WHERE %s LIMIT :limit)', $table, $where);
            $deleted = (int) $this->connection->executeStatement(\sprintf(
                '%2$s DELETE FROM %1$s o WHERE o.ctid IN (SELECT ctid FROM batch) AND EXISTS (SELECT 1 FROM %1$s n WHERE n.field = :to AND (%3$s) IS NOT DISTINCT FROM (%4$s))',
                $table,
                $batch,
                implode(', ', array_map(static fn (string $c): string => 'n.'.trim($c), explode(',', $key))),
                implode(', ', array_map(static fn (string $c): string => 'o.'.trim($c), explode(',', $key))),
            ), [...$parameters, 'to' => $to]);

            return $deleted + (int) $this->connection->executeStatement(\sprintf('%2$s UPDATE %1$s SET field = :to WHERE ctid IN (SELECT ctid FROM batch)', $table, $batch), [...$parameters, 'to' => $to]);
        }

        $column = 'content_pending_revision.base' === $place ? "base -> 'fields'" : 'fields';
        // The value under the new name if it's there, or else under the first old name that has one
        $moved = null === $to ? "({$column}) - CAST(:names AS text[])" : \sprintf(
            'CASE WHEN jsonb_exists(%1$s, CAST(:to AS text)) THEN (%1$s) - CAST(:names AS text[]) ELSE ((%1$s) - CAST(:names AS text[])) || jsonb_build_object(CAST(:to AS text), coalesce(%2$s)) END',
            $column,
            implode(', ', array_map(fn (string $name): string => \sprintf('(%s) -> %s', $column, $this->connection->quote($name)), $names)),
        );
        $set = 'content_pending_revision.base' === $place ? "base = jsonb_set(base, '{fields}', {$moved})" : "fields = {$moved}";

        return (int) $this->connection->executeStatement(
            // MATERIALIZED: the planner may otherwise run the batch's query again, and change more rows than the limit
            \sprintf('WITH batch AS MATERIALIZED (SELECT id FROM %1$s WHERE %3$s LIMIT :limit FOR UPDATE SKIP LOCKED) UPDATE %1$s SET %2$s WHERE id IN (SELECT id FROM batch)', $table, $set, $where),
            null === $to ? $parameters : [...$parameters, 'to' => $to],
        );
    }

    /**
     * @param list<string> $values
     */
    private function array(array $values): string
    {
        return '{'.implode(',', array_map(static fn (string $value): string => '"'.addcslashes($value, '"\\').'"', $values)).'}';
    }
}
