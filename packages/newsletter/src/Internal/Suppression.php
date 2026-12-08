<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Quire\Clock\Instant;
use Quire\PersonalData\AddressFingerprints;
use Quire\PersonalData\EmailAddress;

/**
 * Addresses the newsletter never mails again: those that bounced for good or complained of spam. Their
 * subscriber is deleted, and only a fingerprint of the address is kept (keyed with the site's own key,
 * which outlives the app secret), to match a later signup against;
 * erasing a person's data leaves it, so a complaint isn't undone by a request to forget.
 *
 * @internal
 */
final readonly class Suppression
{
    public const string PURPOSE = 'quire-newsletter.suppression';

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private AddressFingerprints $fingerprints,
    ) {
    }

    /**
     * @param 'bounce'|'complaint' $reason
     */
    public function suppress(string $email, string $reason): void
    {
        $hash = $this->hash($email);

        if (null === $hash) {
            return;
        }

        $this->connection->transactional(function () use ($email, $reason, $hash): void {
            $this->connection->executeStatement('DELETE FROM quire.newsletter_subscriber WHERE email = ?', [mb_strtolower($email)]);
            $this->connection->executeStatement(
                'INSERT INTO quire.newsletter_suppression (hash, reason, created_at) VALUES (?, ?, ?) ON CONFLICT (hash) DO NOTHING',
                [$hash, $reason, $this->clock->now()->format(Instant::SQL)],
                [ParameterType::BINARY],
            );
        });
    }

    public function suppressed(string $email): bool
    {
        $hash = $this->hash($email);

        return null !== $hash && false !== $this->connection->fetchOne('SELECT 1 FROM quire.newsletter_suppression WHERE hash = ?', [$hash], [ParameterType::BINARY]);
    }

    private function hash(string $email): ?string
    {
        try {
            return $this->fingerprints->of(EmailAddress::parse($email), self::PURPOSE);
        } catch (\InvalidArgumentException) {
            return null; // not an address: nothing to suppress, nothing to match
        }
    }
}
