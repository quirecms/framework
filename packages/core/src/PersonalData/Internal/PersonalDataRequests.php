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

        // An export's address is forgotten once the file is delivered (end()); an erase's once it's done
        if (self::ERASE === $request['kind'] && self::DONE === $status) {
            $this->end($id, self::DONE);
        }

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
        $progress = $this->get($id)['progress'];

        foreach ($progress as $part => $state) {
            if (\is_array($state)) {
                unset($state['groups']);
                $progress[$part] = $state;
            }
        }

        $this->connection->executeStatement(
            'UPDATE quire.personal_data_request SET email = NULL, status = ?, progress = ?, completed_at = coalesce(completed_at, ?) WHERE id = ?',
            [$status, json_encode((object) $progress, \JSON_THROW_ON_ERROR), $this->clock->now()->format(Instant::SQL), $id],
        );
    }

    /**
     * @return array{kind: string, status: string, email: ?string, progress: array<mixed>}
     */
    public function get(string $id): array
    {
        $row = $this->connection->fetchAssociative('SELECT kind, status, email, progress FROM quire.personal_data_request WHERE id = ?', [$id]);

        if (false === $row || !\is_string($row['kind']) || !\is_string($row['status']) || !\is_string($row['progress'])) {
            throw new \InvalidArgumentException(\sprintf('There\'s no request "%s".', $id));
        }

        $progress = json_decode($row['progress'], true);

        return ['kind' => $row['kind'], 'status' => $row['status'], 'email' => \is_string($row['email']) ? $row['email'] : null, 'progress' => \is_array($progress) ? $progress : []];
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
                : ['exported' => array_sum(array_map(static fn (mixed $g): int => \is_array($g) && \is_array($g['items'] ?? null) ? \count($g['items']) : 0, \is_array($state['groups'] ?? null) ? $state['groups'] : []))];
        }

        return $counts;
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
