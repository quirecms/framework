<?php

declare(strict_types=1);

namespace Quire\SecurityTxt;

use Psr\Clock\ClockInterface;
use Quire\Settings\Settings;

/**
 * The site's /.well-known/security.txt (RFC 9116), made from its settings: whom to tell about a security
 * problem, the policy for it, and until when that holds.
 *
 * It expires 364 days after the contacts were last checked ("site.security_reviewed_at"), never later:
 * a file whose date moved by itself would vouch for contacts nobody looked at. The date is set whenever
 * the contacts or the policy change, and an owner who checked them sets it to that day.
 *
 * @internal
 */
final readonly class SecurityTxt
{
    public const string CONTACTS = 'site.security_contacts';

    public const string POLICY = 'site.security_policy';

    public const string REVIEWED_AT = 'site.security_reviewed_at';

    /** How long a check of the contacts holds: under the RFC's recommended year */
    public const int VALID_DAYS = 364;

    /** The site report warns from this many days before it expires */
    public const int WARN_DAYS = 30;

    public function __construct(
        private Settings $settings,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<string>
     */
    public function contacts(): array
    {
        return array_values(array_filter($this->settings->getList(self::CONTACTS), \is_string(...)));
    }

    /**
     * When the file stops being valid; null while the contacts were never checked.
     */
    public function expires(): ?\DateTimeImmutable
    {
        $reviewed = $this->settings->get(self::REVIEWED_AT);

        if (!\is_string($reviewed)) {
            return null;
        }

        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $reviewed, new \DateTimeZone('UTC'));

        return false === $day ? null : $day->modify('+'.self::VALID_DAYS.' days');
    }

    /**
     * The file, or null while the site has no contact (or never had them checked).
     *
     * @param string|null $canonical The file's own address; null leaves it out
     * @param string|null $siteUrl   The site's address, for a policy given as a path; null leaves such a policy out
     */
    public function render(?string $canonical, ?string $siteUrl): ?string
    {
        $contacts = $this->contacts();
        $expires = $this->expires();

        if ([] === $contacts || !$expires instanceof \DateTimeImmutable) {
            return null;
        }

        $lines = array_map(static fn (string $contact): string => 'Contact: '.$contact, $contacts);
        $lines[] = 'Expires: '.$expires->format('Y-m-d\TH:i:s\Z');
        $policy = $this->settings->get(self::POLICY);

        if (\is_string($policy) && '' !== $policy && (!str_starts_with($policy, '/') || null !== $siteUrl)) {
            $lines[] = 'Policy: '.(str_starts_with($policy, '/') ? rtrim((string) $siteUrl, '/').$policy : $policy);
        }

        $lines[] = 'Preferred-Languages: '.$this->settings->getString('site.locale');

        if (null !== $canonical) {
            $lines[] = 'Canonical: '.$canonical;
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * What the site report says: nothing while it's valid for more than WARN_DAYS.
     */
    public function warning(): ?string
    {
        if ([] === $this->contacts()) {
            return null;
        }

        $expires = $this->expires();

        if (!$expires instanceof \DateTimeImmutable) {
            return \sprintf('The security contacts were never confirmed, so /.well-known/security.txt isn\'t served. Check them and set "%s" to today\'s date.', self::REVIEWED_AT);
        }

        $now = $this->clock->now();

        if ($expires <= $now) {
            return \sprintf('/.well-known/security.txt expired on %s, so it tells security researchers its contacts may be out of date. Check them and set "%s" to today\'s date.', $expires->format('Y-m-d'), self::REVIEWED_AT);
        }

        if ($expires <= $now->modify('+'.self::WARN_DAYS.' days')) {
            return \sprintf('/.well-known/security.txt expires on %s. Check the security contacts and set "%s" to today\'s date.', $expires->format('Y-m-d'), self::REVIEWED_AT);
        }

        return null;
    }
}
