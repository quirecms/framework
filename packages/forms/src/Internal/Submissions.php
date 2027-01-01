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
    private const string SELECT = 'SELECT s.id, s.form, s."values", s.subject_email, s.created_at, v.definition FROM quire.forms_submission s JOIN quire.forms_version v ON v.id = s.version_id';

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
     * The ID of the version of the form a submission was sent with.
     */
    public function versionOf(string $id): ?string
    {
        $version = $this->connection->fetchOne('SELECT version_id FROM quire.forms_submission WHERE id = ?', [$id]);

        return \is_string($version) ? $version : null;
    }

    /**
     * @return array{id: string, form: string, values: array<string, mixed>, subject_email: ?string, created_at: string, definition: array<string, mixed>}|null
     */
    public function find(string $id): ?array
    {
        return $this->hydrate($this->connection->fetchAllAssociative(self::SELECT.' WHERE s.id = ?', [$id]))[0] ?? null;
    }

    /**
     * One page of the submissions whose subject is this address, oldest first.
     *
     * @return list<array{id: string, form: string, values: array<string, mixed>, subject_email: ?string, created_at: string, definition: array<string, mixed>}>
     */
    public function ofSubject(string $email, int $limit, int $offset): array
    {
        return $this->hydrate($this->connection->fetchAllAssociative(self::SELECT.' WHERE lower(s.subject_email) = lower(?) ORDER BY s.created_at, s.id LIMIT ? OFFSET ?', [$email, $limit, $offset]));
    }

    /**
     * How many of a form's submissions hold a value of this field.
     */
    public function holding(string $form, string $fieldId): int
    {
        $count = $this->connection->fetchOne('SELECT count(*) FROM quire.forms_submission WHERE form = ? AND jsonb_exists("values", ?)', [$form, $fieldId]);

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Each form with submissions: how many, and its label as last sent.
     *
     * @return array<string, array{count: int, label: string}> By form name
     */
    public function counts(): array
    {
        $rows = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT s.form, count(*) AS count,
                   (SELECT v.definition ->> 'label' FROM quire.forms_version v WHERE v.form = s.form ORDER BY v.created_at DESC LIMIT 1) AS label
            FROM quire.forms_submission s
            GROUP BY s.form
            SQL);
        $counts = [];

        /** @var list<array{form: string, count: int, label: ?string}> $rows */
        foreach ($rows as $row) {
            $counts[$row['form']] = ['count' => $row['count'], 'label' => $row['label'] ?? $row['form']];
        }

        return $counts;
    }

    /**
     * A page of a form's submissions, newest first.
     *
     * @return array{rows: list<array{id: string, form: string, values: array<string, mixed>, subject_email: ?string, created_at: string, definition: array<string, mixed>}>, total: int}
     */
    public function page(string $form, int $page, int $perPage): array
    {
        /** @var int $total */
        $total = $this->connection->fetchOne('SELECT count(*) FROM quire.forms_submission WHERE form = ?', [$form]);
        $rows = $this->connection->fetchAllAssociative(self::SELECT.' WHERE s.form = ? ORDER BY s.created_at DESC, s.id DESC LIMIT ? OFFSET ?', [$form, $perPage, ($page - 1) * $perPage]);

        return ['rows' => $this->hydrate($rows), 'total' => $total];
    }

    /**
     * The submissions of the same form just before and just after this one, by when they came.
     *
     * @return array{older: ?string, newer: ?string} Their IDs
     */
    public function beside(string $form, string $id): array
    {
        $beside = function (string $sql) use ($form, $id): ?string {
            $found = $this->connection->fetchOne($sql, [$form, $id]);

            return \is_string($found) ? $found : null;
        };

        return [
            'older' => $beside('SELECT s.id FROM quire.forms_submission s WHERE s.form = ? AND (s.created_at, s.id) < (SELECT o.created_at, o.id FROM quire.forms_submission o WHERE o.id = ?) ORDER BY s.created_at DESC, s.id DESC LIMIT 1'),
            'newer' => $beside('SELECT s.id FROM quire.forms_submission s WHERE s.form = ? AND (s.created_at, s.id) > (SELECT o.created_at, o.id FROM quire.forms_submission o WHERE o.id = ?) ORDER BY s.created_at, s.id LIMIT 1'),
        ];
    }

    /**
     * Every submission of a form, oldest first, in batches: for an export.
     *
     * @return iterable<array{id: string, form: string, values: array<string, mixed>, subject_email: ?string, created_at: string, definition: array<string, mixed>}>
     */
    public function each(string $form, int $batch = 500): iterable
    {
        $after = ['-infinity', '00000000-0000-0000-0000-000000000000'];

        do {
            $rows = $this->hydrate($this->connection->fetchAllAssociative(self::SELECT.' WHERE s.form = ? AND (s.created_at, s.id) > (CAST(? AS timestamptz), CAST(? AS uuid)) ORDER BY s.created_at, s.id LIMIT ?', [$form, ...$after, $batch]));

            foreach ($rows as $row) {
                yield $row;
                $after = [$row['created_at'], $row['id']];
            }
        } while (\count($rows) === $batch);
    }

    /**
     * The versions a form was sent with, newest first.
     *
     * @return list<array<string, mixed>> Their definitions
     */
    public function versions(string $form): array
    {
        $definitions = [];

        /** @var list<string> $rows */
        $rows = $this->connection->fetchFirstColumn('SELECT definition FROM quire.forms_version WHERE form = ? ORDER BY created_at DESC, id', [$form]);

        foreach ($rows as $json) {
            /** @var array<string, mixed> $definition */
            $definition = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
            $definitions[] = $definition;
        }

        return $definitions;
    }

    public function delete(string $id): bool
    {
        return 1 === $this->connection->executeStatement('DELETE FROM quire.forms_submission WHERE id = ?', [$id]);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array{id: string, form: string, values: array<string, mixed>, subject_email: ?string, created_at: string, definition: array<string, mixed>}>
     */
    private function hydrate(array $rows): array
    {
        $submissions = [];

        foreach ($rows as $row) {
            /** @var array{id: string, form: string, values: string, subject_email: ?string, created_at: string, definition: string} $row */
            /** @var array<string, mixed> $values */
            $values = json_decode($row['values'], true, flags: \JSON_THROW_ON_ERROR);
            /** @var array<string, mixed> $definition */
            $definition = json_decode($row['definition'], true, flags: \JSON_THROW_ON_ERROR);
            $submissions[] = ['id' => $row['id'], 'form' => $row['form'], 'values' => $values, 'subject_email' => $row['subject_email'], 'created_at' => $row['created_at'], 'definition' => $definition];
        }

        return $submissions;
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
