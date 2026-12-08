<?php

declare(strict_types=1);

namespace Quire\PersonalData\Internal;

use Doctrine\DBAL\Connection;
use Quire\PersonalData\EmailAddress;

/**
 * Fingerprints of email addresses: HMAC-SHA256 with the site's own key (made when Quire was installed,
 * kept in the database and so in backups), so an address can be recognized later without being kept.
 *
 * @internal
 */
final class PersonalDataKey
{
    private ?string $key = null;

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return string 32 raw bytes
     */
    public function fingerprint(EmailAddress $email): string
    {
        return hash_hmac('sha256', $email->value, $this->key(), true);
    }

    /**
     * A MAC of anything with the site's key, for {@see \Quire\PersonalData\AddressFingerprints}.
     *
     * @return string 32 raw bytes
     */
    public function mac(string $data): string
    {
        return hash_hmac('sha256', $data, $this->key(), true);
    }

    private function key(): string
    {
        if (null === $this->key) {
            $value = $this->connection->fetchOne("SELECT encode(value, 'hex') FROM quire.site_key WHERE name = 'personal_data'");

            if (!\is_string($value) || 64 !== \strlen($value)) {
                throw new \LogicException('The site has no key for personal data: run the database migrations.');
            }

            $this->key = (string) hex2bin($value);
        }

        return $this->key;
    }
}
