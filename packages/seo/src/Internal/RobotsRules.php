<?php

declare(strict_types=1);

namespace Quire\Seo\Internal;

use Quire\Seo\SeoSettings;
use Quire\Settings\Settings;
use Quire\Settings\SettingValidatorInterface;

/**
 * The site's own robots.txt rules (the setting "quire-seo.robots_rules"): groups of "User-agent:" lines
 * and their "Allow:" and "Disallow:" rules, with comments and blank lines. Nothing else is accepted:
 * Quire writes the "Sitemap:" line itself, Google ignores "Crawl-delay", and anything more would be
 * text robots.txt doesn't define.
 *
 * @internal
 */
final readonly class RobotsRules implements SettingValidatorInterface
{
    public const int MAX_LINES = 200;

    public const int MAX_VALUE = 500;

    /** A directive and its value: visible ASCII, no spaces; a comment may follow */
    private const string RULE = '/^(user-agent|allow|disallow)[ \t]*:[ \t]*([\x21-\x22\x24-\x7E]{0,500})[ \t]*(?:#[^\x00-\x08\x0A-\x1F\x7F]*)?$/i';

    private const string COMMENT = '/^#[^\x00-\x08\x0A-\x1F\x7F]*$/';

    public function validate(string $key, mixed $value, Settings $settings): ?string
    {
        return SeoSettings::ROBOTS_RULES === $key && \is_string($value) ? self::violation($value) : null;
    }

    /**
     * Why the rules aren't valid, or null when they are.
     */
    public static function violation(string $rules): ?string
    {
        $lines = self::lines($rules);

        if (\count($lines) > self::MAX_LINES) {
            return \sprintf('At most %d lines.', self::MAX_LINES);
        }

        $agent = false;

        foreach ($lines as $index => $line) {
            $number = $index + 1;

            if ('' === $line || 1 === preg_match(self::COMMENT, $line)) {
                continue;
            }

            if (1 !== preg_match(self::RULE, $line, $match)) {
                return 1 === preg_match('/^sitemap[ \t]*:/i', $line)
                    ? \sprintf('Line %d: leave out "Sitemap:"; Quire adds the sitemap\'s line itself.', $number)
                    : \sprintf('Line %d isn\'t a rule: use "User-agent:", "Allow:" or "Disallow:" and a value without spaces (at most %d characters), a comment starting with "#", or a blank line.', $number, self::MAX_VALUE);
            }

            $directive = strtolower($match[1]);

            if ('user-agent' === $directive) {
                if ('' === $match[2]) {
                    return \sprintf('Line %d: "User-agent:" names a crawler, e.g. "Googlebot", or "*" for all.', $number);
                }

                $agent = true;
            } elseif (!$agent) {
                return \sprintf('Line %d: a rule belongs to a group, so start with a "User-agent:" line, e.g. "User-agent: *".', $number);
            } elseif ('' !== $match[2] && !str_starts_with($match[2], '/') && !str_starts_with($match[2], '*')) {
                return \sprintf('Line %d: a path starts with "/", e.g. "Disallow: /drafts/".', $number);
            }
        }

        return null;
    }

    /**
     * The rules' lines, without trailing spaces, as robots.txt gets them.
     *
     * @return list<string>
     */
    public static function lines(string $rules): array
    {
        $rules = trim(str_replace(["\r\n", "\r"], "\n", $rules));

        return '' === $rules ? [] : array_map(rtrim(...), explode("\n", $rules));
    }
}
