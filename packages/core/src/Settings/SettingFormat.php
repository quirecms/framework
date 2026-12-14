<?php

declare(strict_types=1);

namespace Quire\Settings;

use Symfony\Component\Mime\Address;

/**
 * What the text of a setting has to be, beyond any text.
 *
 * @api
 */
enum SettingFormat: string
{
    /** An email address, e.g. "news@example.com" */
    case Email = 'email';
    /** Who an email comes from: an address, with or without a name, e.g. "News <news@example.com>" */
    case Sender = 'sender';
    /** An https:// or http:// address */
    case Url = 'url';

    /**
     * Why the text isn't one, or null when it is.
     */
    public function refusal(string $text): ?string
    {
        return match ($this) {
            self::Email => self::isAddress($text) && !str_contains($text, '<') ? null : 'Use an email address, e.g. "news@example.com".',
            self::Sender => self::isAddress($text) ? null : 'Use an email address, e.g. "news@example.com" or "News <news@example.com>".',
            self::Url => false !== filter_var($text, \FILTER_VALIDATE_URL) && 1 === preg_match('#^https?://#i', $text) ? null : 'Use a web address, e.g. "https://example.com/page".',
        };
    }

    private static function isAddress(string $text): bool
    {
        try {
            Address::create($text);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
