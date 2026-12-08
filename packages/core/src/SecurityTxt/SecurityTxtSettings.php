<?php

declare(strict_types=1);

namespace Quire\SecurityTxt;

use Psr\Clock\ClockInterface;
use Quire\Settings\Event\SettingChanged;
use Quire\Settings\Settings;
use Quire\Settings\SettingValidatorInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Checks the security.txt settings, and dates the contacts' check when they or the policy change.
 *
 * @internal
 */
#[AsEventListener(event: SettingChanged::class, method: 'changed')]
final readonly class SecurityTxtSettings implements SettingValidatorInterface
{
    public function __construct(
        private Settings $settings,
        private ClockInterface $clock,
    ) {
    }

    public function validate(string $key, mixed $value, Settings $settings): ?string
    {
        return match ($key) {
            SecurityTxt::CONTACTS => \is_array($value) ? $this->contacts($value) : null,
            SecurityTxt::POLICY => \is_string($value) && '' !== $value && !str_starts_with($value, '/') && !$this->isHttps($value)
                ? 'give a page of the site, e.g. "/security", or an https:// address.'
                : (\is_string($value) && $this->unsafe($value) ? 'it can\'t contain spaces or line breaks.' : null),
            SecurityTxt::REVIEWED_AT => \is_string($value) && !$this->isDay($value) ? 'give a date as YYYY-MM-DD, e.g. "2026-12-08".' : null,
            default => null,
        };
    }

    public function changed(SettingChanged $event): void
    {
        if (!\in_array($event->key, [SecurityTxt::CONTACTS, SecurityTxt::POLICY], true)) {
            return;
        }

        $this->settings->set(SecurityTxt::REVIEWED_AT, $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'));
    }

    /**
     * @param array<mixed> $contacts
     */
    private function contacts(array $contacts): ?string
    {
        foreach ($contacts as $contact) {
            if (!\is_string($contact) || $this->unsafe($contact) || !($this->isHttps($contact) || 1 === preg_match('/^mailto:[^@\s]+@[^@\s]+\.[^@\s]+$/', $contact) || 1 === preg_match('/^tel:\+?[0-9-]+$/', $contact))) {
                return \sprintf('%s isn\'t a contact: give "mailto:" and an email address, an https:// address, or "tel:" and a number.', json_encode($contact));
            }
        }

        return null;
    }

    private function isHttps(string $value): bool
    {
        return str_starts_with($value, 'https://') && false !== filter_var($value, \FILTER_VALIDATE_URL);
    }

    private function isDay(string $value): bool
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return false !== $day && $day->format('Y-m-d') === $value;
    }

    /** A line break would add a field of its own to the file */
    private function unsafe(string $value): bool
    {
        return 1 === preg_match('/[\s\x00-\x1F\x7F]/', $value);
    }
}
