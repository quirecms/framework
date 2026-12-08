<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Quire\Clock\Instant;

/**
 * Who each issue goes to, and each mail's unsubscribe link. Sending is at least once: a mail is marked
 * sent right after the transport takes it, so a worker that dies between the two sends it again, with a
 * link of its own; the first link keeps working.
 *
 * @internal
 */
final readonly class Deliveries
{
    /** A batch a worker took and didn't finish is taken again after this long */
    public const int CLAIM_MINUTES = 10;

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Takes up to $limit unsent deliveries of an issue to send, so no other worker sends them meanwhile.
     * Those whose address unsubscribed meanwhile are skipped, not taken.
     *
     * @param int<1, max> $limit
     *
     * @return list<array{id: string, subscriber_id: string, email: string, confirmed_at: ?string}>
     */
    public function claim(string $issueId, int $limit): array
    {
        $now = $this->clock->now();
        $this->connection->executeStatement(
            <<<'SQL'
                UPDATE quire.newsletter_delivery d SET skipped_at = ?
                FROM quire.newsletter_subscriber s
                WHERE s.id = d.subscriber_id AND d.issue_id = ? AND d.sent_at IS NULL AND d.skipped_at IS NULL AND s.status <> 'subscribed'
                SQL,
            [$now->format(Instant::SQL), $issueId],
        );

        /** @var list<array{id: string, subscriber_id: string, email: string, confirmed_at: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                WITH taken AS (
                    UPDATE quire.newsletter_delivery SET claimed_at = ?
                    WHERE id IN (
                        SELECT id FROM quire.newsletter_delivery
                        WHERE issue_id = ? AND sent_at IS NULL AND skipped_at IS NULL AND (claimed_at IS NULL OR claimed_at < ?)
                        ORDER BY id LIMIT ? FOR UPDATE SKIP LOCKED
                    )
                    RETURNING id, subscriber_id
                )
                SELECT t.id, t.subscriber_id, s.email, s.confirmed_at FROM taken t JOIN quire.newsletter_subscriber s ON s.id = t.subscriber_id ORDER BY t.id
                SQL,
            [$now->format(Instant::SQL), $issueId, $now->modify(\sprintf('-%d minutes', self::CLAIM_MINUTES))->format(Instant::SQL), $limit],
            [3 => ParameterType::INTEGER],
        );

        return $rows;
    }

    public function sent(string $deliveryId): void
    {
        $this->connection->executeStatement('UPDATE quire.newsletter_delivery SET sent_at = ? WHERE id = ?', [$this->clock->now()->format(Instant::SQL), $deliveryId]);
    }

    /**
     * Deliveries of the issue neither sent nor skipped.
     */
    public function left(string $issueId): int
    {
        $count = $this->connection->fetchOne('SELECT count(*) FROM quire.newsletter_delivery WHERE issue_id = ? AND sent_at IS NULL AND skipped_at IS NULL', [$issueId]);

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * A new unsubscribe link for one delivery's mail.
     *
     * @return string Its token, "selector.verifier"
     */
    public function unsubscribeToken(string $deliveryId): string
    {
        $selector = Tokens::random(16);
        $verifier = Tokens::random(32);
        $this->connection->executeStatement(
            'INSERT INTO quire.newsletter_unsubscribe (delivery_id, selector, verifier_hash, created_at) VALUES (?, ?, ?, ?)',
            [$deliveryId, $selector, hash('sha256', $verifier, true), $this->clock->now()->format(Instant::SQL)],
            [2 => ParameterType::BINARY],
        );

        return $selector.'.'.$verifier;
    }

    /**
     * The subscriber an unsubscribe link is for; null for an unknown selector or a wrong verifier alike.
     */
    public function subscriberOf(string $token): ?string
    {
        [$selector, $verifier] = Tokens::parse($token) ?? [null, null];

        if (null === $selector || null === $verifier) {
            return null;
        }

        $row = $this->connection->fetchAssociative('SELECT d.subscriber_id, u.verifier_hash FROM quire.newsletter_unsubscribe u JOIN quire.newsletter_delivery d ON d.id = u.delivery_id WHERE u.selector = ?', [$selector]);

        if (false === $row || !\is_string($row['subscriber_id']) || !hash_equals(Tokens::bytes($row['verifier_hash']), hash('sha256', $verifier, true))) {
            return null;
        }

        return $row['subscriber_id'];
    }
}
