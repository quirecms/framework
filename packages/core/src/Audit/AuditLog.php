<?php

declare(strict_types=1);

namespace Quire\Audit;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Quire\Audit\Event\AuditEntryRecorded;
use Quire\Audit\Internal\AuditContext;
use Quire\Clock\Instant;
use Quire\User\User;
use Quire\User\UserRepository;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The audit log: who did what, when, and how (in the admin, on the command line, in a background job).
 *
 * Core records its own actions from its events (content, users, roles and permissions, settings,
 * themes, extensions, sign-ins). Extensions record theirs with {@see record()}, e.g. from a listener of
 * their own events. Details must never hold secrets (passwords, tokens, sensitive settings), and should
 * point to data rather than copy it, e.g. a revision's ID rather than the text.
 *
 * Recording never fails the action: when the entry can't be written, the error is logged.
 *
 * @api
 */
final class AuditLog implements ResetInterface
{
    /** Repeated actions within this many minutes update one entry, with {@see record()}'s $coalesce */
    public const int COALESCE_MINUTES = 15;

    public const string RETENTION_SETTING = 'quire.audit.retention_days';

    /** Times compared with the stored ones keep their fractions: cut to the second, "until" could leave out its own second */
    private const string PRECISE = 'Y-m-d\\TH:i:s.uP';

    public const string ABILITY = 'quire.audit.view';

    /** Who gave or took protected permissions: kept however old, and never undone */
    private const array KEPT = ['role.strict_granted', 'role.strict_revoked', 'user.strict_roles_changed'];

    /** What a job or a command did for nobody: its entries are one run */
    private const string RUN = "(actor_id IS NULL AND origin <> 'web')";

    private const string COLUMNS = 'id, occurred_at, last_at, repeats, action, actor_id, actor_name, origin, via, subject_type, subject_id, subject_label, details, command, correlation_id';

    /**
     * Entries of the current request, command or job, by ID. Only the current one's are kept, so a
     * long-running command (thousands of actions) doesn't hold them all.
     *
     * @var array<string, AuditEntry>
     */
    private array $recorded = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly AuditContext $context,
        private readonly UserRepository $users,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly ClockInterface $clock,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Adds an entry for the current user (or console command, or job).
     *
     * @param string                  $action   What happened: your extension's ID, a dot and a verb in the past tense, e.g. "acme-shop.order_refunded"
     * @param array<string, mixed>    $details  JSON-encodable; never secrets
     * @param string|null             $command  The console command that does the same, e.g. "bin/console acme-shop:refund 1042"
     * @param string|null             $actorId  Who did it when nobody is signed in, e.g. who scheduled what a job does now
     * @param bool                    $coalesce Whether a repeat of this action on this subject by the same user within
     *                                          {@see COALESCE_MINUTES} updates their last entry instead, e.g. for autosaving
     * @param \DateTimeImmutable|null $at       When it happened, e.g. the time of the change it records, so the two
     *                                          agree; the clock's by default
     *
     * @return AuditEntry|null Null when it couldn't be written
     */
    public function record(
        string $action,
        ?string $subjectType = null,
        ?string $subjectId = null,
        ?string $subjectLabel = null,
        array $details = [],
        ?string $command = null,
        ?string $actorId = null,
        bool $coalesce = false,
        ?\DateTimeImmutable $at = null,
    ): ?AuditEntry {
        $at = ($at ?? $this->clock->now())->format(Instant::SQL);

        try {
            $user = $this->context->user();
            $actorId = $user->id ?? $actorId;
            $actorName = $user instanceof User ? $user->displayName : (null === $actorId ? null : $this->users->find($actorId)?->displayName);
            $origin = $this->context->origin();
            $correlationId = $this->context->correlationId();
            $json = $this->json($details);

            // A savepoint inside the caller's transaction: a failure here doesn't abort theirs.
            $row = $this->connection->transactional(function () use ($action, $subjectType, $subjectId, $subjectLabel, $details, $json, $command, $actorId, $actorName, $origin, $correlationId, $coalesce, $at): array|false {
                $previous = $coalesce && null !== $subjectId ? $this->connection->fetchAssociative(
                    'SELECT id, details FROM quire.audit_entry
                     WHERE action = ? AND subject_type IS NOT DISTINCT FROM ? AND subject_id = ? AND actor_id IS NOT DISTINCT FROM ? AND origin = ?
                       AND last_at > CAST(? AS timestamptz) - make_interval(mins => ?)
                     ORDER BY last_at DESC LIMIT 1
                     FOR UPDATE',
                    [$action, $subjectType, $subjectId, $actorId, $origin->value, $at, self::COALESCE_MINUTES],
                ) : false;

                if (false !== $previous) {
                    return $this->connection->fetchAssociative(
                        'UPDATE quire.audit_entry SET last_at = ?, repeats = repeats + 1, details = ?::jsonb, command = ?, subject_label = ?
                         WHERE id = ? RETURNING '.self::COLUMNS,
                        [$at, $this->json($this->merge($this->details($previous['details']), $details)), $command, $subjectLabel, $previous['id']],
                    );
                }

                return $this->connection->fetchAssociative(
                    'INSERT INTO quire.audit_entry (action, actor_id, actor_name, origin, via, subject_type, subject_id, subject_label, details, command, correlation_id, occurred_at, last_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?)
                     RETURNING '.self::COLUMNS,
                    [$action, $actorId, $actorName, $origin->value, $this->context->via(), $subjectType, $subjectId, $subjectLabel, $json, $command, $correlationId, $at, $at],
                );
            });
        } catch (\Throwable $e) {
            $this->logger?->error('Couldn\'t record "{action}" in the audit log: {message}', ['action' => $action, 'message' => $e->getMessage(), 'exception' => $e]);

            return null;
        }

        return \is_array($row) ? $this->recorded($this->entry($row)) : null;
    }

    /**
     * Changes an entry this process recorded, e.g. when a later event says more about the same action.
     *
     * @param array<string, mixed> $details Merged into the entry's
     *
     * @internal
     */
    public function amend(AuditEntry $entry, string $action, array $details = [], ?string $command = null, ?string $actorId = null): ?AuditEntry
    {
        try {
            $actorName = null === $actorId ? $entry->actorName : $this->users->find($actorId)?->displayName;
            $row = $this->connection->fetchAssociative(
                'UPDATE quire.audit_entry SET action = ?, details = details || ?::jsonb, command = ?, actor_id = ?, actor_name = ? WHERE id = ? RETURNING '.self::COLUMNS,
                [$action, $this->json($details), $command, $actorId ?? $entry->actorId, $actorName, $entry->id],
            );
        } catch (\Throwable $e) {
            $this->logger?->error('Couldn\'t record "{action}" in the audit log: {message}', ['action' => $action, 'message' => $e->getMessage(), 'exception' => $e]);

            return null;
        }

        if (!\is_array($row)) {
            return null;
        }

        unset($this->recorded[$entry->id]);

        return $this->recorded($this->entry($row));
    }

    /**
     * The entries this process recorded during the current request, command or job (until reset),
     * oldest first, e.g. to show the user the commands that do the same.
     *
     * @return list<AuditEntry>
     */
    public function recordedNow(): array
    {
        $correlationId = $this->context->correlationId();

        return array_values(array_filter($this->recorded, static fn (AuditEntry $entry): bool => $entry->correlationId === $correlationId));
    }

    /**
     * @param int $page Starting at 1
     */
    public function find(AuditQuery $query = new AuditQuery(), int $page = 1, int $perPage = 50): AuditPage
    {
        $page = max(1, $page);
        $perPage = max(1, min(500, $perPage));
        [$where, $parameters] = $this->where($query);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::COLUMNS.', count(*) OVER () AS total FROM quire.audit_entry'.$where.' ORDER BY last_at DESC, id DESC LIMIT ? OFFSET ?',
            [...$parameters, $perPage, ($page - 1) * $perPage],
        );
        $total = [] === $rows ? $this->count($where, $parameters) : (int) $this->scalar($rows[0]['total'] ?? 0);

        return new AuditPage(array_map($this->entry(...), $rows), $page, $perPage, $total);
    }

    /**
     * As {@see find()}, with what a job or a console command did for nobody in one go as one entry: its
     * latest that matches. So a job that made hundreds of entries takes one place, on one page.
     *
     * @internal
     *
     * @param int $page Starting at 1
     */
    public function findRuns(AuditQuery $query, int $page = 1, int $perPage = 50): AuditPage
    {
        $page = max(1, $page);
        $perPage = max(1, min(500, $perPage));
        [$where, $parameters] = $this->where($query);
        $ranked = 'SELECT '.self::COLUMNS.', row_number() OVER (PARTITION BY CASE WHEN '.self::RUN.' THEN correlation_id ELSE id END ORDER BY last_at DESC, id DESC) AS place FROM quire.audit_entry'.$where;
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::COLUMNS.', count(*) OVER () AS total FROM ('.$ranked.') ranked WHERE place = 1 ORDER BY last_at DESC, id DESC LIMIT ? OFFSET ?',
            [...$parameters, $perPage, ($page - 1) * $perPage],
        );
        $total = [] === $rows
            ? (int) $this->scalar($this->connection->fetchOne('SELECT count(DISTINCT CASE WHEN '.self::RUN.' THEN correlation_id ELSE id END) FROM quire.audit_entry'.$where, $parameters))
            : (int) $this->scalar($rows[0]['total'] ?? 0);

        return new AuditPage(array_map($this->entry(...), $rows), $page, $perPage, $total);
    }

    /**
     * What each of these runs ({@see findRuns()}) did that matches: the same action on the same kind of
     * content as one, with how many entries it has and the latest of them; most first.
     *
     * @internal
     *
     * @param list<string> $correlationIds
     *
     * @return array<string, list<array{entry: AuditEntry, count: int}>> By correlation ID
     */
    public function runs(array $correlationIds, AuditQuery $query): array
    {
        if ([] === $correlationIds) {
            return [];
        }

        [$where, $parameters] = $this->where($query);
        $same = "correlation_id, action, details->>'type', details->>'transition'";
        $ranked = 'SELECT '.self::COLUMNS.', count(*) OVER (PARTITION BY '.$same.') AS entries, row_number() OVER (PARTITION BY '.$same.' ORDER BY last_at DESC, id DESC) AS place FROM quire.audit_entry'
            .('' === $where ? ' WHERE ' : $where.' AND ').self::RUN.' AND correlation_id = ANY(CAST(? AS uuid[]))';
        $runs = [];

        foreach ($this->connection->fetchAllAssociative('SELECT * FROM ('.$ranked.') ranked WHERE place = 1 ORDER BY entries DESC, last_at DESC, id DESC', [...$parameters, $this->textArray($correlationIds)]) as $row) {
            $entry = $this->entry($row);
            $runs[$entry->correlationId][] = ['entry' => $entry, 'count' => (int) $this->scalar($row['entries'])];
        }

        return $runs;
    }

    /**
     * The latest entry about each of the subjects, in one query, e.g. to tell for a page of entries which
     * came last about what they changed. Entries of $exceptActions don't count.
     *
     * @param iterable<array{0: string, 1: string}> $subjects      Each a subject's type and ID
     * @param list<string>                          $exceptActions
     *
     * @return array<string, string> The latest entry's ID, by "type id"; subjects without entries are left out
     */
    public function latestAbout(iterable $subjects, array $exceptActions = []): array
    {
        $types = $ids = [];

        foreach ($subjects as [$type, $id]) {
            $types[] = $type;
            $ids[] = $id;
        }

        if ([] === $types) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT ON (e.subject_type, e.subject_id) e.subject_type, e.subject_id, e.id
             FROM quire.audit_entry e
             JOIN unnest(CAST(? AS text[]), CAST(? AS text[])) AS s(type, id) ON e.subject_type = s.type AND e.subject_id = s.id
             WHERE e.action <> ALL(CAST(? AS text[]))
             ORDER BY e.subject_type, e.subject_id, e.last_at DESC, e.id DESC',
            [$this->textArray($types), $this->textArray($ids), $this->textArray($exceptActions)],
        );
        $latest = [];

        foreach ($rows as $row) {
            $latest[$this->scalar($row['subject_type']).' '.$this->scalar($row['subject_id'])] = $this->scalar($row['id']);
        }

        return $latest;
    }

    /**
     * @param list<string> $values
     */
    private function textArray(array $values): string
    {
        return '{'.implode(',', array_map(static fn (string $value): string => '"'.addcslashes($value, '"\\').'"', $values)).'}';
    }

    /**
     * How many entries match on each day, in a time zone, e.g. for bars of the last 30 days. Days without
     * any are left out.
     *
     * @return array<string, int> By day ("2026-10-26"), oldest first
     */
    public function countByDay(AuditQuery $query, \DateTimeZone $timezone): array
    {
        [$where, $parameters] = $this->where($query);
        $counts = [];

        foreach ($this->connection->fetchAllKeyValue("SELECT to_char(last_at AT TIME ZONE ?, 'YYYY-MM-DD') AS day, count(*) FROM quire.audit_entry".$where.' GROUP BY 1 ORDER BY 1', [$timezone->getName(), ...$parameters]) as $day => $count) {
            $counts[(string) $day] = (int) $this->scalar($count);
        }

        return $counts;
    }

    /**
     * How many entries match of each action, e.g. to filter by what was done.
     *
     * @return array<string, int> By action, most first
     */
    public function countByAction(AuditQuery $query): array
    {
        [$where, $parameters] = $this->where($query);
        $counts = [];

        foreach ($this->connection->fetchAllKeyValue('SELECT action, count(*) FROM quire.audit_entry'.$where.' GROUP BY 1 ORDER BY 2 DESC, 1', $parameters) as $action => $count) {
            $counts[(string) $action] = (int) $this->scalar($count);
        }

        return $counts;
    }

    /**
     * Who did the entries that match, most first, e.g. to filter by person.
     *
     * @return array<string, array{name: ?string, count: int}> By actor's ID; entries without an actor are left out
     */
    public function countByActor(AuditQuery $query, int $limit = 10): array
    {
        [$where, $parameters] = $this->where($query);
        $counts = [];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT actor_id, max(actor_name) AS name, count(*) AS n FROM quire.audit_entry'.('' === $where ? ' WHERE' : $where.' AND').' actor_id IS NOT NULL GROUP BY 1 ORDER BY 3 DESC, 2 LIMIT ?',
            [...$parameters, max(1, $limit)],
        );

        foreach ($rows as $row) {
            if (\is_string($row['actor_id'])) {
                $counts[$row['actor_id']] = ['name' => \is_string($row['name']) ? $row['name'] : null, 'count' => (int) $this->scalar($row['n'])];
            }
        }

        return $counts;
    }

    public function get(string $id): ?AuditEntry
    {
        if (1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id)) {
            return null;
        }

        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM quire.audit_entry WHERE id = ?', [$id]);

        return false === $row ? null : $this->entry($row);
    }

    /**
     * Deletes the entries last changed before the given time.
     *
     * @return int How many were deleted
     */
    public function prune(\DateTimeImmutable $before): int
    {
        return (int) $this->connection->executeStatement('DELETE FROM quire.audit_entry WHERE last_at < ? AND NOT action = ANY(?::text[])', [$before->format(\DATE_ATOM), '{'.implode(',', self::KEPT).'}']);
    }

    public function reset(): void
    {
        $this->recorded = [];
    }

    private function recorded(AuditEntry $entry): AuditEntry
    {
        $first = reset($this->recorded);

        if (false !== $first && $first->correlationId !== $entry->correlationId) {
            $this->recorded = [];
        }

        // Moved to the end when a repeated action updated it.
        unset($this->recorded[$entry->id]);
        $this->recorded[$entry->id] = $entry;

        try {
            $this->dispatcher->dispatch(new AuditEntryRecorded($entry));
        } catch (\Throwable $e) {
            $this->logger?->error('A listener of AuditEntryRecorded failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
        }

        return $entry;
    }

    /**
     * @return array{string, list<mixed>}
     */
    private function where(AuditQuery $query): array
    {
        $conditions = [];
        $parameters = [];

        foreach (['actor_id' => $query->actorId, 'subject_type' => $query->subjectType, 'subject_id' => $query->subjectId, 'correlation_id' => $query->correlationId, 'origin' => $query->origin?->value] as $column => $value) {
            if (null !== $value) {
                $conditions[] = $column.' = ?';
                $parameters[] = $value;
            }
        }

        if (null !== $query->automatic) {
            $conditions[] = ($query->automatic ? '' : 'NOT ')."(origin = 'job' AND actor_id IS NULL)";
        }

        if (null !== $query->action) {
            $prefix = str_ends_with($query->action, '.');
            $conditions[] = $prefix ? "action LIKE ? ESCAPE '\\'" : 'action = ?';
            $parameters[] = $prefix ? addcslashes($query->action, '%_\\').'%' : $query->action;
        }

        if ([] !== $query->exceptActions) {
            $conditions[] = 'action NOT IN ('.implode(', ', array_fill(0, \count($query->exceptActions), '?')).')';
            array_push($parameters, ...$query->exceptActions);
        }

        $text = trim((string) $query->text);

        if ('' !== $text) {
            // No index: the activity is searched within a period, which the index on last_at narrows.
            $pattern = '%'.addcslashes($text, '%_\\').'%';
            $conditions[] = '(subject_label ILIKE ? OR actor_name ILIKE ? OR action ILIKE ?'.([] === $query->textActions ? '' : ' OR action IN ('.implode(', ', array_fill(0, \count($query->textActions), '?')).')').')';
            array_push($parameters, $pattern, $pattern, $pattern, ...$query->textActions);
        }

        if ($query->since instanceof \DateTimeImmutable) {
            $conditions[] = 'last_at >= ?';
            $parameters[] = $query->since->format(self::PRECISE);
        }

        if ($query->until instanceof \DateTimeImmutable) {
            $conditions[] = 'occurred_at < ?';
            $parameters[] = $query->until->format(self::PRECISE);
        }

        return [[] === $conditions ? '' : ' WHERE '.implode(' AND ', $conditions), $parameters];
    }

    /**
     * @param list<mixed> $parameters
     */
    private function count(string $where, array $parameters): int
    {
        return (int) $this->scalar($this->connection->fetchOne('SELECT count(*) FROM quire.audit_entry'.$where, $parameters));
    }

    private function scalar(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '0';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function entry(array $row): AuditEntry
    {
        return new AuditEntry(
            id: $this->string($row['id']),
            occurredAt: Instant::parse($this->string($row['occurred_at'])),
            action: $this->string($row['action']),
            actorId: $this->nullable($row['actor_id']),
            actorName: $this->nullable($row['actor_name']),
            origin: Origin::from($this->string($row['origin'])),
            via: $this->nullable($row['via']),
            subjectType: $this->nullable($row['subject_type']),
            subjectId: $this->nullable($row['subject_id']),
            subjectLabel: $this->nullable($row['subject_label']),
            details: $this->details($row['details']),
            command: $this->nullable($row['command']),
            correlationId: $this->string($row['correlation_id']),
            repeats: (int) $this->scalar($row['repeats']),
            lastAt: Instant::parse($this->string($row['last_at'])),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function details(mixed $json): array
    {
        $details = json_decode($this->string($json), true, flags: \JSON_THROW_ON_ERROR);

        return \is_array($details) ? array_filter($details, \is_string(...), \ARRAY_FILTER_USE_KEY) : [];
    }

    /**
     * Details of a repeated action: lists are joined, other values replaced.
     *
     * @param array<string, mixed> $previous
     * @param array<string, mixed> $details
     *
     * @return array<string, mixed>
     */
    private function merge(array $previous, array $details): array
    {
        foreach ($details as $key => $value) {
            $previous[$key] = \is_array($value) && array_is_list($value) && \is_array($previous[$key] ?? null) && array_is_list($previous[$key])
                ? array_values(array_unique([...$previous[$key], ...$value], \SORT_REGULAR))
                : $value;
        }

        return $previous;
    }

    /**
     * @param array<string, mixed> $details
     */
    private function json(array $details): string
    {
        return json_encode((object) $details, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }

    private function string(mixed $value): string
    {
        return \is_string($value) ? $value : throw new \UnexpectedValueException('A column of quire.audit_entry isn\'t text.');
    }

    private function nullable(mixed $value): ?string
    {
        return null === $value ? null : $this->string($value);
    }
}
