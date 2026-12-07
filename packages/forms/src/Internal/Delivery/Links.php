<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Delivery;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Quire\Clock\Instant;

/**
 * The download links forms mail: each for one submission and one file, working for {@see DAYS} days and
 * {@see USES} downloads. A link is a selector, which finds it, and a verifier, kept only as a hash. It's
 * made unusable when its submission is stored, so limits count it at once, and armed with a new verifier
 * by the job that mails it: no secret waits in the queue.
 *
 * @internal
 */
final readonly class Links
{
    public const int DAYS = 7;

    public const int USES = 5;

    /** Links one address gets in a day, from all forms */
    public const int PER_ADDRESS = 3;

    /** A link for the same address and file isn't sent again sooner */
    public const int RESEND_SECONDS = 60;

    private const string COLUMNS = 'l.id, l.submission_id, l.selector, l.content_id, l.field, l.created_at, l.expires_at, l.uses, l.max_uses, s.subject_email';

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    /**
     * A link for the submission's file, not usable until {@see arm()}ed. A newer link for the same
     * submission and file ends the ones before it.
     *
     * @return string Its ID
     */
    public function create(string $submissionId, string $contentId, string $field): string
    {
        $now = $this->clock->now();
        $this->connection->executeStatement('UPDATE quire.forms_link SET expires_at = ? WHERE submission_id = ? AND content_id = ? AND field = ? AND expires_at > ?', [$now->format(Instant::SQL), $submissionId, $contentId, $field, $now->format(Instant::SQL)]);

        $id = $this->connection->fetchOne(
            'INSERT INTO quire.forms_link (submission_id, selector, verifier_hash, content_id, field, created_at, expires_at, max_uses) VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [$submissionId, $this->random(16), hash('sha256', random_bytes(32), true), $contentId, $field, $now->format(Instant::SQL), $now->modify(\sprintf('+%d days', self::DAYS))->format(Instant::SQL), self::USES],
            [2 => ParameterType::BINARY],
        );
        \assert(\is_string($id));

        return $id;
    }

    /**
     * Gives the link a new verifier, and returns its token for the email; null when it's gone.
     */
    public function arm(string $id): ?string
    {
        $verifier = $this->random(32);
        $selector = $this->connection->fetchOne('UPDATE quire.forms_link SET verifier_hash = ? WHERE id = ? RETURNING selector', [hash('sha256', $verifier, true), $id], [ParameterType::BINARY]);

        return \is_string($selector) ? $selector.'.'.$verifier : null;
    }

    /**
     * The link the token is for, whether or not it still works; null for any token that isn't one.
     *
     * @return array{id: string, submission_id: string, selector: string, content_id: string, field: string, created_at: string, expires_at: string, uses: int, max_uses: int, subject_email: ?string}|null
     */
    public function find(string $token): ?array
    {
        [$selector, $verifier] = $this->parse($token) ?? [null, null];

        if (null === $selector || null === $verifier) {
            return null;
        }

        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.', l.verifier_hash FROM quire.forms_link l JOIN quire.forms_submission s ON s.id = l.submission_id WHERE l.selector = ?', [$selector]);

        if (false === $row || !hash_equals($this->bytes($row['verifier_hash']), hash('sha256', $verifier, true))) {
            return null;
        }

        return $this->link($row);
    }

    /**
     * The link with this ID, for the job that mails it.
     *
     * @return array{id: string, submission_id: string, selector: string, content_id: string, field: string, created_at: string, expires_at: string, uses: int, max_uses: int, subject_email: ?string}|null
     */
    public function get(string $id): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM quire.forms_link l JOIN quire.forms_submission s ON s.id = l.submission_id WHERE l.id = ?', [$id]);

        return false === $row ? null : $this->link($row);
    }

    /**
     * Spends one download, if the token is right and the link still works, in one statement: the
     * verifier is checked by it too, so knowing a selector alone spends nothing, and no two presses spend
     * more than its uses.
     *
     * @return array{id: string, submission_id: string, selector: string, content_id: string, field: string, created_at: string, expires_at: string, uses: int, max_uses: int, subject_email: ?string}|null
     */
    public function spend(string $token): ?array
    {
        [$selector, $verifier] = $this->parse($token) ?? [null, null];

        if (null === $selector || null === $verifier) {
            return null;
        }

        $row = $this->connection->fetchAssociative(
            'UPDATE quire.forms_link l SET uses = l.uses + 1 FROM quire.forms_submission s WHERE s.id = l.submission_id AND l.selector = ? AND l.verifier_hash = ? AND l.uses < l.max_uses AND l.expires_at > ? RETURNING '.self::COLUMNS.', l.verifier_hash',
            [$selector, hash('sha256', $verifier, true), $this->clock->now()->format(Instant::SQL)],
            [1 => ParameterType::BINARY],
        );

        // The database compared the hash; compared again in constant time all the same
        if (false === $row || !hash_equals($this->bytes($row['verifier_hash']), hash('sha256', $verifier, true))) {
            return null;
        }

        return $this->link($row);
    }

    /**
     * Links made for the address in the last day, from every form.
     */
    public function sentToday(string $email): int
    {
        $count = $this->connection->fetchOne(
            'SELECT count(*) FROM quire.forms_link l JOIN quire.forms_submission s ON s.id = l.submission_id WHERE lower(s.subject_email) = lower(?) AND l.created_at > ?',
            [$email, $this->clock->now()->modify('-1 day')->format(Instant::SQL)],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Whether a link for the address and file was made less than {@see RESEND_SECONDS} ago.
     */
    public function sentJustNow(string $email, string $contentId, string $field): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM quire.forms_link l JOIN quire.forms_submission s ON s.id = l.submission_id WHERE lower(s.subject_email) = lower(?) AND l.content_id = ? AND l.field = ? AND l.created_at > ?',
            [$email, $contentId, $field, $this->clock->now()->modify(\sprintf('-%d seconds', self::RESEND_SECONDS))->format(Instant::SQL)],
        );
    }

    /**
     * A submission's links, newest first.
     *
     * @return list<array{id: string, submission_id: string, selector: string, content_id: string, field: string, created_at: string, expires_at: string, uses: int, max_uses: int, subject_email: ?string}>
     */
    public function of(string $submissionId): array
    {
        return array_map($this->link(...), $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM quire.forms_link l JOIN quire.forms_submission s ON s.id = l.submission_id WHERE l.submission_id = ? ORDER BY l.created_at DESC, l.id DESC', [$submissionId]));
    }

    /**
     * Deletes links that ended a month ago and have a newer one for the same submission and file.
     */
    public function prune(): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM quire.forms_link l WHERE l.expires_at < ? AND EXISTS (SELECT 1 FROM quire.forms_link n WHERE n.submission_id = l.submission_id AND n.content_id = l.content_id AND n.field = l.field AND n.created_at > l.created_at)',
            [$this->clock->now()->modify('-30 days')->format(Instant::SQL)],
        );
    }

    /**
     * Whether a link works now.
     *
     * @param array{expires_at: string, uses: int, max_uses: int} $link
     */
    public function works(array $link): bool
    {
        return $link['uses'] < $link['max_uses'] && Instant::parse($link['expires_at']) > $this->clock->now();
    }

    /**
     * @return array{string, string}|null Selector and verifier
     */
    private function parse(string $token): ?array
    {
        return 1 === preg_match('/^([A-Za-z0-9_-]{22})\.([A-Za-z0-9_-]{43})$/D', $token, $parts) ? [$parts[1], $parts[2]] : null;
    }

    /**
     * @param int<1, max> $bytes
     */
    private function random(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    private function bytes(mixed $value): string
    {
        return \is_resource($value) ? (string) stream_get_contents($value) : (\is_string($value) ? $value : '');
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{id: string, submission_id: string, selector: string, content_id: string, field: string, created_at: string, expires_at: string, uses: int, max_uses: int, subject_email: ?string}
     */
    private function link(array $row): array
    {
        $text = static fn (string $key): string => \is_string($row[$key] ?? null) ? $row[$key] : '';

        return [
            'id' => $text('id'),
            'submission_id' => $text('submission_id'),
            'selector' => $text('selector'),
            'content_id' => $text('content_id'),
            'field' => $text('field'),
            'created_at' => $text('created_at'),
            'expires_at' => $text('expires_at'),
            'uses' => is_numeric($row['uses'] ?? null) ? (int) $row['uses'] : 0,
            'max_uses' => is_numeric($row['max_uses'] ?? null) ? (int) $row['max_uses'] : 0,
            'subject_email' => \is_string($row['subject_email'] ?? null) ? $row['subject_email'] : null,
        ];
    }
}
