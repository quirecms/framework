<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Quire\Clock\Instant;

/**
 * The newsletter's subscribers, one row per address, and the links that confirm them. Nobody is
 * subscribed until they press the button behind a confirm link: a signup or an opt-in only makes a
 * pending row. A confirm link is a selector, which finds it, and a verifier, kept only as a hash; links
 * don't end one another, so a mail sent twice leaves both working until they expire.
 *
 * @internal
 */
final readonly class Subscribers
{
    /** A confirm link works this long */
    public const int CONFIRM_DAYS = 7;

    /** Pending addresses are deleted this long after their last link, unsubscribed ones after unsubscribing */
    public const int KEEP_DAYS = 30;

    private const string COLUMNS = 's.id, s.email, s.status, s.source, s.wording, s.created_at, s.last_link_at, s.confirmed_at, s.unsubscribed_at';

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private Suppression $suppression,
    ) {
    }

    /**
     * Makes the address pending (new, or unsubscribed before), or refreshes what a pending one agreed to.
     * An earlier unsubscribe stays on record until the address is confirmed again: typing an address
     * doesn't erase its owner's opt-out.
     * Each write is its own transaction (a savepoint inside the caller's), so a failure leaves the caller's
     * own work usable.
     *
     * @return string|null The subscriber to send a confirm link to; null when already subscribed, or never
     *                     to be mailed again (it bounced or complained)
     */
    public function signUp(string $email, string $source, string $wording): ?string
    {
        if ($this->suppression->suppressed($email)) {
            return null;
        }

        return $this->connection->transactional(function () use ($email, $source, $wording): ?string {
            $now = $this->clock->now()->format(Instant::SQL);
            $id = $this->connection->fetchOne(
                <<<'SQL'
                    INSERT INTO quire.newsletter_subscriber (email, status, source, wording, created_at)
                    VALUES (?, 'pending', ?, ?, ?)
                    ON CONFLICT (email) DO UPDATE SET status = 'pending', source = EXCLUDED.source, wording = EXCLUDED.wording
                        WHERE quire.newsletter_subscriber.status <> 'subscribed'
                    RETURNING id
                    SQL,
                [mb_strtolower($email), $source, $wording, $now],
            );

            return \is_string($id) ? $id : null;
        });
    }

    /**
     * @return array{id: string, email: string, status: string, source: string, wording: string, created_at: string, last_link_at: ?string, confirmed_at: ?string, unsubscribed_at: ?string}|null
     */
    public function byEmail(string $email): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM quire.newsletter_subscriber s WHERE s.email = lower(?)', [$email]);

        return false === $row ? null : $this->subscriber($row);
    }

    /**
     * @return array{id: string, email: string, status: string, source: string, wording: string, created_at: string, last_link_at: ?string, confirmed_at: ?string, unsubscribed_at: ?string}|null
     */
    public function get(string $id): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM quire.newsletter_subscriber s WHERE s.id = ?', [$id]);

        return false === $row ? null : $this->subscriber($row);
    }

    /**
     * A new confirm link for a pending subscriber.
     *
     * @return string|null Its token, "selector.verifier"; null when the subscriber isn't pending
     */
    public function link(string $subscriberId): ?string
    {
        return $this->connection->transactional(function () use ($subscriberId): ?string {
            $now = $this->clock->now();
            $pending = $this->connection->executeStatement("UPDATE quire.newsletter_subscriber SET last_link_at = ? WHERE id = ? AND status = 'pending'", [$now->format(Instant::SQL), $subscriberId]);

            if (1 !== $pending) {
                return null;
            }

            $selector = Tokens::random(16);
            $verifier = Tokens::random(32);
            $this->connection->executeStatement(
                'INSERT INTO quire.newsletter_confirmation (subscriber_id, selector, verifier_hash, created_at, expires_at) VALUES (?, ?, ?, ?, ?)',
                [$subscriberId, $selector, hash('sha256', $verifier, true), $now->format(Instant::SQL), $now->modify(\sprintf('+%d days', self::CONFIRM_DAYS))->format(Instant::SQL)],
                [2 => ParameterType::BINARY],
            );

            return $selector.'.'.$verifier;
        });
    }

    /**
     * The subscriber a confirm link is for, whether or not it still works; null for an unknown selector
     * or a wrong verifier alike.
     *
     * @return array{subscriber: array{id: string, email: string, status: string, source: string, wording: string, created_at: string, last_link_at: ?string, confirmed_at: ?string, unsubscribed_at: ?string}, expires_at: string, works: bool}|null
     */
    public function find(string $token): ?array
    {
        [$selector, $verifier] = Tokens::parse($token) ?? [null, null];

        if (null === $selector || null === $verifier) {
            return null;
        }

        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.', c.verifier_hash, c.expires_at AS link_expires_at FROM quire.newsletter_confirmation c JOIN quire.newsletter_subscriber s ON s.id = c.subscriber_id WHERE c.selector = ?', [$selector]);

        if (false === $row || !hash_equals(Tokens::bytes($row['verifier_hash']), hash('sha256', $verifier, true))) {
            return null;
        }

        $expires = \is_string($row['link_expires_at']) ? $row['link_expires_at'] : '';

        return ['subscriber' => $this->subscriber($row), 'expires_at' => $expires, 'works' => Instant::parse($expires) > $this->clock->now()];
    }

    /**
     * Subscribes the address a working confirm link is for, in one statement: the verifier's hash is
     * part of it, so a selector alone changes nothing.
     *
     * @return bool Whether it was pending and now is subscribed
     */
    public function confirm(string $token): bool
    {
        [$selector, $verifier] = Tokens::parse($token) ?? [null, null];

        if (null === $selector || null === $verifier) {
            return false;
        }

        $now = $this->clock->now()->format(Instant::SQL);

        return 1 === (int) $this->connection->executeStatement(
            <<<'SQL'
                UPDATE quire.newsletter_subscriber s SET status = 'subscribed', confirmed_at = ?, unsubscribed_at = NULL
                FROM quire.newsletter_confirmation c
                WHERE c.subscriber_id = s.id AND c.selector = ? AND c.verifier_hash = ? AND c.expires_at > ? AND s.status = 'pending'
                SQL,
            [$now, $selector, hash('sha256', $verifier, true), $now],
            [2 => ParameterType::BINARY],
        );
    }

    /**
     * Takes the address off the list, from an unsubscribe link: idempotent.
     */
    public function unsubscribe(string $id): void
    {
        $this->connection->executeStatement("UPDATE quire.newsletter_subscriber SET status = 'unsubscribed', unsubscribed_at = ? WHERE id = ? AND status = 'subscribed'", [$this->clock->now()->format(Instant::SQL), $id]);
    }

    /**
     * Puts an address that unsubscribed back on the list, from its unsubscribe link, which proves the
     * address is theirs.
     */
    public function resubscribe(string $id): void
    {
        $now = $this->clock->now()->format(Instant::SQL);
        $this->connection->executeStatement("UPDATE quire.newsletter_subscriber SET status = 'subscribed', source = 'resubscribe', confirmed_at = ?, unsubscribed_at = NULL WHERE id = ? AND status = 'unsubscribed'", [$now, $id]);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{id: string, email: string, status: string, source: string, wording: string, created_at: string, last_link_at: ?string, confirmed_at: ?string, unsubscribed_at: ?string}
     */
    private function subscriber(array $row): array
    {
        $text = static fn (string $key): string => \is_string($row[$key] ?? null) ? $row[$key] : '';
        $time = static fn (string $key): ?string => \is_string($row[$key] ?? null) ? $row[$key] : null;

        return [
            'id' => $text('id'),
            'email' => $text('email'),
            'status' => $text('status'),
            'source' => $text('source'),
            'wording' => $text('wording'),
            'created_at' => $text('created_at'),
            'last_link_at' => $time('last_link_at'),
            'confirmed_at' => $time('confirmed_at'),
            'unsubscribed_at' => $time('unsubscribed_at'),
        ];
    }
}
