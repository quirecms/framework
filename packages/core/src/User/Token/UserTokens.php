<?php

declare(strict_types=1);

namespace Quire\User\Token;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Quire\Clock\Instant;
use Quire\User\User;
use Quire\User\UserRepository;

/**
 * One-time tokens for links emailed to users, e.g. to reset a password or confirm an email.
 *
 * A token is a selector, which finds it, and a secret verifier, which is stored only as a SHA-256 hash: the
 * table alone gives nobody working links. A token works once, until it expires, and only while the user's
 * email is the one it was sent to. Issuing a new token for a purpose replaces the user's earlier ones.
 *
 * @internal
 */
final readonly class UserTokens
{
    public const string PASSWORD_RESET = 'password_reset';

    public const string EMAIL_VERIFICATION = 'email_verification';

    /** A new user, invited by an admin, chooses their password */
    public const string INVITATION = 'invitation';

    /** A user chooses a new password, as someone who manages them asked: nobody sets it for them */
    public const string PASSWORD_CHANGE = 'password_change';

    public function __construct(
        private Connection $connection,
        private UserRepository $users,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return string The token for the link, e.g. "3f2a….Zk9x…"
     */
    public function issue(User $user, string $purpose, \DateInterval $lifetime): string
    {
        $selector = bin2hex(random_bytes(16));
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $now = $this->clock->now();

        $this->connection->transactional(function () use ($user, $purpose, $lifetime, $selector, $verifier, $now): void {
            // The user's earlier tokens for the purpose, and anyone's expired ones, stop working.
            $this->connection->executeStatement('DELETE FROM quire.user_token WHERE (user_id = ? AND purpose = ?) OR expires_at <= ?', [$user->id, $purpose, $now->format(Instant::SQL)]);
            $this->connection->executeStatement(
                'INSERT INTO quire.user_token (selector, verifier_hash, user_id, purpose, email, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$selector, hash('sha256', $verifier), $user->id, $purpose, $user->email, $now->format(Instant::SQL), $now->add($lifetime)->format(Instant::SQL)],
            );
        });

        return $selector.'.'.$verifier;
    }

    /**
     * Whether a token for the purpose was issued to the user since the given time, e.g. to send at most
     * one email every few minutes.
     */
    public function issuedSince(User $user, string $purpose, \DateTimeImmutable $since): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM quire.user_token WHERE user_id = ? AND purpose = ? AND created_at > ?',
            [$user->id, $purpose, $since->format(\DATE_ATOM)],
        );
    }

    /**
     * The tokens for the purpose not used yet, expired ones too: when each user's was issued and until when it works.
     *
     * @param list<string>|null $userIds Only these users' tokens
     *
     * @return array<string, array{issuedAt: \DateTimeImmutable, expiresAt: \DateTimeImmutable}> By user ID
     */
    public function issued(string $purpose, ?array $userIds = null): array
    {
        if ([] === $userIds) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT user_id, max(created_at) AS issued_at, max(expires_at) AS expires_at FROM quire.user_token WHERE purpose = ?'
            .(null === $userIds ? '' : ' AND user_id IN ('.implode(', ', array_fill(0, \count($userIds), '?')).')').' GROUP BY user_id',
            [$purpose, ...$userIds ?? []],
        );
        $issued = [];

        foreach ($rows as $row) {
            if (\is_string($row['user_id']) && \is_string($row['issued_at']) && \is_string($row['expires_at'])) {
                $issued[$row['user_id']] = ['issuedAt' => Instant::parse($row['issued_at']), 'expiresAt' => Instant::parse($row['expires_at'])];
            }
        }

        return $issued;
    }

    /**
     * The user the token is for, if it's valid; it stays valid.
     */
    public function check(string $token, string $purpose): ?User
    {
        return $this->find($token, $purpose);
    }

    /**
     * The user the token is for, if it's valid, and every token of theirs for the purpose stops working.
     */
    public function consume(string $token, string $purpose): ?User
    {
        return $this->connection->transactional(function () use ($token, $purpose): ?User {
            $user = $this->find($token, $purpose, lock: true);

            if ($user instanceof User) {
                $this->connection->executeStatement('DELETE FROM quire.user_token WHERE user_id = ? AND purpose = ?', [$user->id, $purpose]);
            }

            return $user;
        });
    }

    private function find(string $token, string $purpose, bool $lock = false): ?User
    {
        $parts = explode('.', $token, 2);

        if (2 !== \count($parts) || 1 !== preg_match('/^[0-9a-f]{32}$/', $parts[0])) {
            return null;
        }

        [$selector, $verifier] = $parts;
        $row = $this->connection->fetchAssociative(
            'SELECT verifier_hash, user_id, email FROM quire.user_token WHERE selector = ? AND purpose = ? AND expires_at > ?'.($lock ? ' FOR UPDATE' : ''),
            [$selector, $purpose, $this->clock->now()->format(Instant::SQL)],
        );

        if (false === $row || !\is_string($row['verifier_hash']) || !hash_equals($row['verifier_hash'], hash('sha256', $verifier))) {
            return null;
        }

        $user = \is_string($row['user_id']) ? $this->users->find($row['user_id']) : null;
        $sentTo = \is_string($row['email']) ? mb_strtolower($row['email']) : null;

        // Sent to an email the user no longer has: whoever reads that inbox now isn't them.
        if (!$user instanceof User || !$user->isActive() || null === $user->email || mb_strtolower($user->email) !== $sentTo) {
            return null;
        }

        return $user;
    }
}
