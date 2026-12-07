<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Quire\Clock\Instant;

/**
 * Where submissions are kept: each with the version of the form it was sent with, its values by field ID.
 *
 * @internal
 */
final readonly class Submissions
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<string, mixed> $values By field ID
     *
     * @return string The submission's ID
     */
    public function store(FormDefinition $form, array $values, ?string $subject): string
    {
        return $this->connection->transactional(function () use ($form, $values, $subject): string {
            $now = $this->clock->now()->format(Instant::SQL);
            $definition = json_encode(self::canonical($form->declared), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
            $version = hash('sha256', $definition);
            $revision = null === $form->document ? null : $this->connection->fetchOne('SELECT revision_id FROM quire.schema_head');

            $this->connection->executeStatement(
                'INSERT INTO quire.forms_version (id, form, document_id, schema_revision_id, definition, created_at) VALUES (?, ?, ?, ?, CAST(? AS jsonb), ?) ON CONFLICT (id) DO NOTHING',
                [$version, $form->name, $form->document, \is_string($revision) ? $revision : null, $definition, $now],
            );

            $id = $this->connection->fetchOne(
                'INSERT INTO quire.forms_submission (form, version_id, "values", subject_email, created_at) VALUES (?, ?, CAST(? AS jsonb), ?, ?) RETURNING id',
                [$form->name, $version, json_encode((object) $values, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), $subject, $now],
            );
            \assert(\is_string($id));

            return $id;
        });
    }

    /**
     * @return array{id: string, form: string, values: array<string, mixed>, subject_email: ?string, created_at: string, definition: array<string, mixed>}|null
     */
    public function find(string $id): ?array
    {
        /** @var array{id: string, form: string, values: string, subject_email: ?string, created_at: string, definition: string}|false $row */
        $row = $this->connection->fetchAssociative('SELECT s.id, s.form, s."values", s.subject_email, s.created_at, v.definition FROM quire.forms_submission s JOIN quire.forms_version v ON v.id = s.version_id WHERE s.id = ?', [$id]);

        if (false === $row) {
            return null;
        }

        /** @var array<string, mixed> $values */
        $values = json_decode($row['values'], true, flags: \JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $definition */
        $definition = json_decode($row['definition'], true, flags: \JSON_THROW_ON_ERROR);

        return ['id' => $row['id'], 'form' => $row['form'], 'values' => $values, 'subject_email' => $row['subject_email'], 'created_at' => $row['created_at'], 'definition' => $definition];
    }

    /**
     * Keys sorted all the way down, so the same form always hashes the same.
     */
    private static function canonical(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}
