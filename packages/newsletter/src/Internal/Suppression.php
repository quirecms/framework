<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Quire\Clock\Instant;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Addresses the newsletter never mails again: those that bounced for good or complained of spam. Their
 * subscriber is deleted, and only a keyed hash of the address is kept, to match a later signup against;
 * erasing a person's data leaves it, so a complaint isn't undone by a request to forget.
 *
 * @internal
 */
final readonly class Suppression
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {
    }

    /**
     * @param 'bounce'|'complaint' $reason
     */
    public function suppress(string $email, string $reason): void
    {
        $this->connection->transactional(function () use ($email, $reason): void {
            $this->connection->executeStatement('DELETE FROM quire.newsletter_subscriber WHERE email = ?', [mb_strtolower($email)]);
            $this->connection->executeStatement(
                'INSERT INTO quire.newsletter_suppression (hash, reason, created_at) VALUES (?, ?, ?) ON CONFLICT (hash) DO NOTHING',
                [$this->hash($email), $reason, $this->clock->now()->format(Instant::SQL)],
                [ParameterType::BINARY],
            );
        });
    }

    public function suppressed(string $email): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM quire.newsletter_suppression WHERE hash = ?', [$this->hash($email)], [ParameterType::BINARY]);
    }

    private function hash(string $email): string
    {
        return hash_hmac('sha256', 'quire-newsletter-suppression|'.mb_strtolower(trim($email)), $this->secret, true);
    }
}
