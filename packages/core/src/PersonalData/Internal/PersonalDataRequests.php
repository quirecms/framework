<?php

declare(strict_types=1);

namespace Quire\PersonalData\Internal;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Quire\Audit\AuditLog;
use Quire\Clock\Instant;
use Quire\PersonalData\EmailAddress;
use Quire\PersonalData\ErasePage;
use Quire\PersonalData\ExportGroup;
use Quire\PersonalData\PersonalDataEraserInterface;
use Quire\PersonalData\PersonalDataExporterInterface;

/**
 * Requests for a person's data: created, confirmed, run page by page with the progress kept after each
 * page (so a crash resumes where it stopped), and ended, when the address is forgotten and only its
 * fingerprint stays. Audit entries name the request, never the address.
 *
 * @internal
 */
final readonly class PersonalDataRequests
{
    /** Strict: admins don't have it unless granted */
    public const string ABILITY = 'quire.personal_data.manage';

    public const string EXPORT = 'export';

    public const string ERASE = 'erase';

    public const string AWAITING_CONFIRMATION = 'awaiting_confirmation';

    public const string CONFIRMED = 'confirmed';

    public const string RUNNING = 'running';

    public const string NEEDS_ADMIN = 'needs_admin';

    public const string DONE = 'done';

    public const string FAILED = 'failed';

    public const string EXPIRED = 'expired';

    public const string CLOSED = 'closed';

    public const string BY_EMAIL_LINK = 'email_link';

    public const string BY_ADMIN = 'admin_checked';

    public const string BY_OPERATOR = 'operator';

    /** How long a confirmation link works */
    public const int CONFIRM_DAYS = 7;

    /** How long an export can be downloaded, and how often */
    public const int EXPORT_HOURS = 72;

    public const int DOWNLOADS = 3;

    /** How long a failed request is kept for a rerun before it expires */
    public const int FAILED_DAYS = 30;

    /** How long a request may hold its address after it was confirmed, e.g. while its mail keeps failing */
    public const int FINISH_DAYS = 7;

    /** How long ended requests are kept, without their address, to show what was done: two years */
    public const int KEEP_DAYS = 730;

    public function __construct(
        private Connection $connection,
        private PersonalDataRegistry $registry,
        private PersonalDataKey $key,
        private AuditLog $audit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param string|null $verifiedBy How the person's identity was checked; null: by the link to be mailed
     */
    public function create(string $kind, EmailAddress $email, ?string $verifiedBy, ?string $note, ?string $createdBy): string
    {
        $now = $this->clock->now()->format(Instant::SQL);
        $id = $this->connection->fetchOne(
            'INSERT INTO quire.personal_data_request (kind, email, email_hmac, status, verified_by, verification_note, created_by, created_at, confirmed_at) VALUES (?, ?, decode(?, \'hex\'), ?, ?, ?, ?, ?, ?) RETURNING id',
            [$kind, $email->value, bin2hex($this->key->fingerprint($email)), null === $verifiedBy ? self::AWAITING_CONFIRMATION : self::CONFIRMED, $verifiedBy, $note, $createdBy, $now, null === $verifiedBy ? null : $now],
        );
        \assert(\is_string($id));
        $this->audit->record('personal_data.request_created', 'personal_data_request', $id, null, ['kind' => $kind, 'verified_by' => $verifiedBy], actorId: $createdBy);

        return $id;
    }

    /**
     * Runs up to $pages pages of a confirmed request.
     *
     * @return string The request's status afterwards
     */
    public function run(string $id, int $pages = \PHP_INT_MAX): string
    {
        $request = $this->get($id);

        if (!\in_array($request['status'], [self::CONFIRMED, self::RUNNING, self::FAILED], true) || !\is_string($request['email'])) {
            return $request['status'];
        }

        $email = EmailAddress::parse($request['email']);
        $progress = $request['progress'];
        $this->connection->executeStatement('UPDATE quire.personal_data_request SET status = ? WHERE id = ?', [self::RUNNING, $id]);
        $implementers = self::EXPORT === $request['kind'] ? $this->registry->exporters() : $this->registry->erasers();

        foreach ($implementers as $implementerId => $implementer) {
            /** @var array{label?: string, page?: int, done?: bool, groups?: list<array{label: string, items: list<mixed>}>, removed?: int, retained?: int, reasons?: list<string>, needsAdmin?: bool, error?: string} $state */
            $state = \is_array($progress[$implementerId] ?? null) ? $progress[$implementerId] : [];
            $state['label'] = $implementer->label();

            while (true !== ($state['done'] ?? false)) {
                if ($pages-- <= 0) {
                    return self::RUNNING;
                }

                $page = ($state['page'] ?? 0) + 1;

                try {
                    // By the request's kind: a service may be both an exporter and an eraser
                    $result = $implementer instanceof PersonalDataExporterInterface && self::EXPORT === $request['kind'] ? $implementer->export($email, $page) : ($implementer instanceof PersonalDataEraserInterface ? $implementer->erase($email, $page) : throw new \LogicException('Not an eraser.'));
                } catch (\Throwable $e) {
                    $progress[$implementerId] = [...$state, 'error' => $e::class];
                    $this->save($id, $progress, self::FAILED);
                    $this->audit->record('personal_data.request_failed', 'personal_data_request', $id, null, ['part' => $implementerId]);

                    return self::FAILED;
                }

                if ($result instanceof ErasePage) {
                    $state['removed'] = ($state['removed'] ?? 0) + $result->removed;
                    $state['retained'] = ($state['retained'] ?? 0) + $result->retained;
                    $state['reasons'] = array_values(array_unique([...$state['reasons'] ?? [], ...$result->reasons]));
                    $state['needsAdmin'] = ($state['needsAdmin'] ?? false) || $result->needsAdmin;
                } else {
                    $state['groups'] = $this->merge($state['groups'] ?? [], $result->groups);
                }

                $state['page'] = $page;
                $state['done'] = $result->done;
                unset($state['error']);
                $progress[$implementerId] = $state;
                $this->save($id, $progress, self::RUNNING);
            }
        }

        $needsAdmin = [] !== array_filter($progress, static fn (mixed $state): bool => \is_array($state) && true === ($state['needsAdmin'] ?? false));
        $status = $needsAdmin ? self::NEEDS_ADMIN : self::DONE;
        $this->save($id, $progress, $status, completed: true);
        $this->audit->record('personal_data.request_completed', 'personal_data_request', $id, null, ['kind' => $request['kind'], 'status' => $status, 'counts' => self::counts($progress)]);

        // The caller ends it (end()) once the person has the result: the address is needed until then
        return $status;
    }

    /**
     * The export as one document: per part, its groups. Personal data: hand it only to the person.
     *
     * @return array<string, array{label: string, groups: list<array{label: string, items: list<mixed>}>}>
     */
    public function exportDocument(string $id): array
    {
        $document = [];

        foreach ($this->get($id)['progress'] as $part => $state) {
            if (\is_string($part) && \is_array($state)) {
                /** @var list<array{label: string, items: list<mixed>}> $groups */
                $groups = \is_array($state['groups'] ?? null) ? $state['groups'] : [];
                $document[$part] = ['label' => \is_string($state['label'] ?? null) ? $state['label'] : $part, 'groups' => $groups];
            }
        }

        return $document;
    }

    /**
     * Ends a request: the address and any exported data are forgotten; the counts, times and fingerprint stay.
     */
    public function end(string $id, string $status): void
    {
        $progress = $this->stripped($this->get($id)['progress']);

        $this->connection->executeStatement(
            'UPDATE quire.personal_data_request SET email = NULL, confirm_hash = NULL, status = ?, progress = ?, completed_at = coalesce(completed_at, ?) WHERE id = ?',
            [$status, json_encode((object) $progress, \JSON_THROW_ON_ERROR), $this->clock->now()->format(Instant::SQL), $id],
        );
    }

    /**
     * A new secret for the request's confirmation link or its export's download link, stored only as a
     * SHA-256 hash: the table alone gives nobody working links. A new one replaces the last.
     *
     * @param 'confirm'|'download' $link
     */
    public function issueSecret(string $id, string $link): string
    {
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->connection->executeStatement(\sprintf('UPDATE quire.personal_data_request SET %s_hash = decode(?, \'hex\') WHERE id = ?', 'confirm' === $link ? 'confirm' : 'download'), [hash('sha256', $secret), $id]);

        return $secret;
    }

    /**
     * Confirms a request through the link mailed to the address, within its days.
     *
     * @return bool Whether it was confirmed now
     */
    public function confirm(string $id, string $secret): bool
    {
        $confirmed = $this->connection->executeStatement(
            "UPDATE quire.personal_data_request SET status = ?, verified_by = ?, confirmed_at = ?, confirm_hash = NULL WHERE id = ? AND status = ? AND confirm_hash = decode(?, 'hex') AND created_at > ?",
            [self::CONFIRMED, self::BY_EMAIL_LINK, $this->clock->now()->format(Instant::SQL), $id, self::AWAITING_CONFIRMATION, hash('sha256', $secret), $this->clock->now()->modify(\sprintf('-%d days', self::CONFIRM_DAYS))->format(Instant::SQL)],
        );

        if (1 === $confirmed) {
            $this->audit->record('personal_data.request_confirmed', 'personal_data_request', $id, null, ['verified_by' => self::BY_EMAIL_LINK]);
        }

        return 1 === $confirmed;
    }

    /**
     * Whether a confirmation link would still work, without using it (for the page that asks to confirm).
     */
    public function mayConfirm(string $id, string $secret): bool
    {
        return false !== $this->connection->fetchOne(
            "SELECT 1 FROM quire.personal_data_request WHERE id = ? AND status = ? AND confirm_hash = decode(?, 'hex') AND created_at > ?",
            [$id, self::AWAITING_CONFIRMATION, hash('sha256', $secret), $this->clock->now()->modify(\sprintf('-%d days', self::CONFIRM_DAYS))->format(Instant::SQL)],
        );
    }

    /**
     * The export's stored file, for its download link: within its hours, a few times.
     *
     * @param bool $take Count this as one of the downloads
     *
     * @return string|null The stored object's ID; null when the link doesn't work
     */
    public function download(string $id, string $secret, bool $take): ?string
    {
        $parameters = [$id, hash('sha256', $secret), $this->clock->now()->format(Instant::SQL), self::DOWNLOADS];
        $where = "id = ? AND download_hash = decode(?, 'hex') AND export_object_id IS NOT NULL AND export_expires_at > ? AND export_downloads < ?";
        $object = $take
            ? $this->connection->fetchOne('UPDATE quire.personal_data_request SET export_downloads = export_downloads + 1 WHERE '.$where.' RETURNING export_object_id', $parameters)
            : $this->connection->fetchOne('SELECT export_object_id FROM quire.personal_data_request WHERE '.$where, $parameters);

        return \is_string($object) ? $object : null;
    }

    public function attachExport(string $id, string $objectId): void
    {
        // The zip is the export's only copy from here: the rows leave the request, their count stays
        $this->connection->executeStatement(
            'UPDATE quire.personal_data_request SET export_object_id = ?, export_expires_at = ?, export_downloads = 0, progress = ? WHERE id = ?',
            [$objectId, $this->clock->now()->modify(\sprintf('+%d hours', self::EXPORT_HOURS))->format(Instant::SQL), json_encode((object) $this->stripped($this->get($id)['progress']), \JSON_THROW_ON_ERROR), $id],
        );
    }

    /**
     * An admin closes a request that waited for them, e.g. once they deleted the account.
     */
    public function close(string $id, string $note, ?string $actorId): void
    {
        if (self::NEEDS_ADMIN !== $this->get($id)['status']) {
            throw new \InvalidArgumentException('Only a request that waits for an admin can be closed.');
        }

        $this->connection->executeStatement('UPDATE quire.personal_data_request SET verification_note = concat_ws(chr(10), verification_note, ?::text) WHERE id = ?', [$note, $id]);
        $this->end($id, self::CLOSED);
        $this->audit->record('personal_data.request_closed', 'personal_data_request', $id, null, [], actorId: $actorId);
    }

    /**
     * The daily clean-up: unconfirmed and long-failed requests expire, as do requests still holding an
     * address days after they were confirmed (e.g. their mail kept failing; except those waiting for an
     * admin); exports past their hours are deleted, and requests older than the retention are forgotten.
     *
     * @return list<string> IDs of the stored export files no longer referenced, to delete
     */
    public function prune(): array
    {
        $now = $this->clock->now();

        foreach ($this->connection->fetchFirstColumn(
            'SELECT id FROM quire.personal_data_request WHERE email IS NOT NULL AND (
                 (status = ? AND created_at <= ?)
                 OR (status = ? AND created_at <= ?)
                 OR (status IN (?, ?, ?) AND coalesce(confirmed_at, created_at) <= ?)
             )',
            [
                self::AWAITING_CONFIRMATION, $now->modify(\sprintf('-%d days', self::CONFIRM_DAYS))->format(Instant::SQL),
                self::FAILED, $now->modify(\sprintf('-%d days', self::FAILED_DAYS))->format(Instant::SQL),
                self::CONFIRMED, self::RUNNING, self::DONE, $now->modify(\sprintf('-%d days', self::FINISH_DAYS))->format(Instant::SQL),
            ],
        ) as $id) {
            \assert(\is_string($id));
            $this->end($id, self::EXPIRED);
        }

        $objects = $this->connection->fetchFirstColumn(
            'UPDATE quire.personal_data_request r SET export_object_id = NULL, download_hash = NULL FROM (SELECT id, export_object_id AS object FROM quire.personal_data_request WHERE export_object_id IS NOT NULL AND export_expires_at <= ? FOR UPDATE) old WHERE r.id = old.id RETURNING old.object',
            [$now->format(Instant::SQL)],
        );
        $this->connection->executeStatement('DELETE FROM quire.personal_data_request WHERE created_at <= ? AND email IS NULL', [$now->modify(\sprintf('-%d days', self::KEEP_DAYS))->format(Instant::SQL)]);

        return array_values(array_filter($objects, is_string(...)));
    }

    /**
     * @return array{kind: string, status: string, email: ?string, progress: array<mixed>, export_object_id: ?string}
     */
    public function get(string $id): array
    {
        $row = $this->connection->fetchAssociative('SELECT kind, status, email, progress, export_object_id FROM quire.personal_data_request WHERE id = ?', [$id]);

        if (false === $row || !\is_string($row['kind']) || !\is_string($row['status']) || !\is_string($row['progress'])) {
            throw new \InvalidArgumentException(\sprintf('There\'s no request "%s".', $id));
        }

        $progress = json_decode($row['progress'], true);

        return ['kind' => $row['kind'], 'status' => $row['status'], 'email' => \is_string($row['email']) ? $row['email'] : null, 'progress' => \is_array($progress) ? $progress : [], 'export_object_id' => \is_string($row['export_object_id']) ? $row['export_object_id'] : null];
    }

    /**
     * Per part, how many rows were erased and kept (an erase), or exported (an export).
     *
     * @param array<mixed> $progress
     *
     * @return array<string, array<string, int>>
     */
    public static function counts(array $progress): array
    {
        $counts = [];

        foreach ($progress as $part => $state) {
            if (!\is_string($part) || !\is_array($state)) {
                continue;
            }

            $counts[$part] = \array_key_exists('removed', $state)
                ? ['removed' => \is_int($state['removed']) ? $state['removed'] : 0, 'retained' => \is_int($state['retained'] ?? null) ? $state['retained'] : 0]
                : ['exported' => \is_int($state['exported'] ?? null) ? $state['exported'] : self::rows($state)];
        }

        return $counts;
    }

    /**
     * The progress without the exported rows, with their count instead.
     *
     * @param array<mixed> $progress
     *
     * @return array<mixed>
     */
    private function stripped(array $progress): array
    {
        foreach ($progress as $part => $state) {
            if (\is_array($state) && \array_key_exists('groups', $state)) {
                $state['exported'] = self::rows($state);
                unset($state['groups']);
                $progress[$part] = $state;
            }
        }

        return $progress;
    }

    /**
     * @param array<mixed> $state
     */
    private static function rows(array $state): int
    {
        return array_sum(array_map(static fn (mixed $g): int => \is_array($g) && \is_array($g['items'] ?? null) ? \count($g['items']) : 0, \is_array($state['groups'] ?? null) ? $state['groups'] : []));
    }

    /**
     * @param array<mixed> $progress
     */
    private function save(string $id, array $progress, string $status, bool $completed = false): void
    {
        $this->connection->executeStatement(
            'UPDATE quire.personal_data_request SET progress = ?, status = ?, completed_at = CASE WHEN ? THEN ?::timestamptz ELSE completed_at END WHERE id = ?',
            [json_encode((object) $progress, \JSON_THROW_ON_ERROR), $status, $completed ? 'true' : 'false', $this->clock->now()->format(Instant::SQL), $id],
        );
    }

    /**
     * Pages add rows to groups of the same name.
     *
     * @param list<array{label: string, items: list<mixed>}> $groups
     * @param list<ExportGroup>                              $page
     *
     * @return list<array{label: string, items: list<mixed>}>
     */
    private function merge(array $groups, array $page): array
    {
        foreach ($page as $group) {
            foreach ($groups as $i => $existing) {
                if ($existing['label'] === $group->label) {
                    $groups[$i]['items'] = [...$existing['items'], ...$group->items];

                    continue 2;
                }
            }

            $groups[] = ['label' => $group->label, 'items' => $group->items];
        }

        return $groups;
    }
}
