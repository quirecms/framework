<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Quire\Schema\SchemaDataParticipantInterface;

/**
 * Removes a purged field's values from a form's submissions, under every version they were sent with.
 *
 * Submissions keep values by field ID, so a renamed field's values stay where they are: renaming moves
 * nothing, and no value is ever stored under a name (count() is 0). Purging finds the field's ID through
 * the versions that named it so; while its values are removed the schema can't change, so no other field
 * takes the name meanwhile.
 *
 * @internal
 */
final readonly class FormSubmissionsParticipant implements SchemaDataParticipantInterface
{
    public function __construct(private Connection $connection)
    {
    }

    public function count(string $kind, string $document, array $names): int
    {
        return 0;
    }

    public function rename(string $kind, string $document, array $from, string $to, int $limit): int
    {
        return 0;
    }

    public function purge(string $kind, string $document, array $names, int $limit): int
    {
        if (FormKind::NAME !== $kind || [] === $names) {
            return 0;
        }

        $ids = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT f ->> \'id\' FROM quire.forms_version v, jsonb_array_elements(v.definition -> \'fields\') f WHERE v.form = ? AND v.document_id IS NOT NULL AND f ->> \'name\' IN (?) AND f ->> \'id\' IS NOT NULL',
            [$document, $names],
            [1 => ArrayParameterType::STRING],
        );

        $ids = array_values(array_filter($ids, \is_string(...)));

        if ([] === $ids) {
            return 0;
        }

        // A batch at a time, each row once; the subject's address goes with the subject's field
        return (int) $this->connection->executeStatement(
            <<<'SQL'
                WITH batch AS MATERIALIZED (
                    SELECT s.id FROM quire.forms_submission s
                    WHERE s.form = ? AND jsonb_exists_any(s."values", CAST(? AS text[]))
                    LIMIT ?
                )
                UPDATE quire.forms_submission s
                SET "values" = s."values" - CAST(? AS text[]),
                    subject_email = CASE WHEN EXISTS (
                        SELECT 1 FROM quire.forms_version v, jsonb_array_elements(v.definition -> 'fields') f
                        WHERE v.id = s.version_id AND (f ->> 'subject')::boolean IS TRUE AND f ->> 'id' = ANY (CAST(? AS text[]))
                    ) THEN NULL ELSE s.subject_email END
                FROM batch WHERE s.id = batch.id
                SQL,
            [$document, $this->array($ids), $limit, $this->array($ids), $this->array($ids)],
        );
    }

    /**
     * @param list<string> $items
     */
    private function array(array $items): string
    {
        return '{'.implode(',', array_map(static fn (string $item): string => '"'.addcslashes($item, '"\\').'"', $items)).'}';
    }
}
