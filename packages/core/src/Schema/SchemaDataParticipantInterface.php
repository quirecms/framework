<?php

declare(strict_types=1);

namespace Quire\Schema;

/**
 * Keeps values of a schema document's fields outside quire.content, e.g. form submissions: moves them
 * when a field is renamed in the admin, and removes them when a retired field is purged.
 *
 * A field may be stored under several names while it's renamed (see
 * {@see \Quire\Content\Field\FieldDefinition::names()}): each call gets all of them. Calls come in
 * batches until count() is 0, and may be repeated after an interruption, so each must be idempotent:
 * a row holding the new name and an old one keeps the new one and loses the old.
 *
 * @experimental
 */
interface SchemaDataParticipantInterface
{
    public const string TAG = 'quire.schema.data_participant';

    /**
     * Rows still holding the field's values under any of the names.
     *
     * @param string       $kind     The document's kind, e.g. "content-type"
     * @param string       $document The document's name, e.g. "event"
     * @param list<string> $names
     */
    public function count(string $kind, string $document, array $names): int;

    /**
     * Moves up to $limit rows' values from the old names to the new one.
     *
     * @param list<string> $from
     *
     * @return int How many rows changed
     */
    public function rename(string $kind, string $document, array $from, string $to, int $limit): int;

    /**
     * Removes up to $limit rows' values under the names, kept revisions and drafts included.
     *
     * @param list<string> $names
     *
     * @return int How many rows changed
     */
    public function purge(string $kind, string $document, array $names, int $limit): int;
}
