<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Quire\Clock\Instant;

/**
 * The credentials the mail provider's webhook sends (HTTP Basic), made here and shown once: the secret is
 * kept only as a hash, and compared in constant time.
 *
 * @internal
 */
final readonly class Webhook
{
    public const string POSTMARK = 'postmark';

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    /**
     * New credentials for the provider, ending the ones before.
     *
     * @return array{string, string} Username and secret
     */
    public function rotate(string $provider): array
    {
        $username = 'quire-'.Tokens::random(6);
        $secret = Tokens::random(32);
        $this->connection->executeStatement(
            'INSERT INTO quire.newsletter_webhook (provider, username, secret_hash, created_at) VALUES (?, ?, ?, ?) ON CONFLICT (provider) DO UPDATE SET username = EXCLUDED.username, secret_hash = EXCLUDED.secret_hash, created_at = EXCLUDED.created_at, last_event_at = NULL',
            [$provider, $username, hash('sha256', $secret, true), $this->clock->now()->format(Instant::SQL)],
            [2 => ParameterType::BINARY],
        );

        return [$username, $secret];
    }

    public function accepts(string $provider, ?string $username, ?string $secret): bool
    {
        $row = $this->connection->fetchAssociative('SELECT username, secret_hash FROM quire.newsletter_webhook WHERE provider = ?', [$provider]);

        // Both compared, whatever the first gives, so the time taken tells nothing
        $user = false !== $row && \is_string($row['username']) && hash_equals($row['username'], $username ?? '');
        $pass = false !== $row && hash_equals(Tokens::bytes($row['secret_hash']), hash('sha256', $secret ?? '', true));

        return $user && $pass;
    }

    public function received(string $provider): void
    {
        $this->connection->executeStatement('UPDATE quire.newsletter_webhook SET last_event_at = ? WHERE provider = ?', [$this->clock->now()->format(Instant::SQL), $provider]);
    }

    /**
     * @return array{created_at: string, last_event_at: ?string}|null
     */
    public function status(string $provider): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT created_at, last_event_at FROM quire.newsletter_webhook WHERE provider = ?', [$provider]);

        return false === $row || !\is_string($row['created_at']) ? null : ['created_at' => $row['created_at'], 'last_event_at' => \is_string($row['last_event_at']) ? $row['last_event_at'] : null];
    }
}
