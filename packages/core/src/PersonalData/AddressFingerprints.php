<?php

declare(strict_types=1);

namespace Quire\PersonalData;

use Quire\PersonalData\Internal\PersonalDataKey;

/**
 * Fingerprints of email addresses, for recognizing an address later without keeping it: e.g. one that
 * must never be mailed again. Keyed with the site's own key, made when Quire was installed and kept in
 * the database (so in backups), not with the app secret, which is rotated after an incident and would
 * then forget every fingerprint. Each purpose gets fingerprints of its own, so one list can't be matched
 * against another's.
 *
 * Whoever has the database and guesses an address can check it; a fingerprint can't be read back.
 *
 * @api
 *
 * @experimental Until a second extension besides quire/newsletter uses it
 */
final readonly class AddressFingerprints
{
    private const string PURPOSE = '/^[a-z][a-z0-9-]*\.[a-z][a-z0-9_.-]{0,63}$/D';

    public function __construct(
        private PersonalDataKey $key,
    ) {
    }

    /**
     * @param string $purpose What it's for, starting with the extension's ID, e.g. "quire-newsletter.suppression"
     *
     * @return string 32 raw bytes
     */
    public function of(EmailAddress $email, string $purpose): string
    {
        if (1 !== preg_match(self::PURPOSE, $purpose)) {
            throw new \InvalidArgumentException(\sprintf('A fingerprint\'s purpose starts with the extension\'s ID, e.g. "acme-crm.blocked", not "%s".', $purpose));
        }

        // An address has no line breaks, so this never equals another purpose's input, or a bare address
        return $this->key->mac("purpose:{$purpose}\n{$email->value}");
    }
}
