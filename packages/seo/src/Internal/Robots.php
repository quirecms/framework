<?php

declare(strict_types=1);

namespace Quire\Seo\Internal;

use Quire\Http\SiteAddress;
use Quire\Seo\SeoSettings;
use Quire\Settings\Settings;

/**
 * The rules robots.txt has at the site's own address: the one place that decides it, for who serves them and who says
 * what they do. Not always what the setting says.
 *
 * @internal
 */
final readonly class Robots
{
    /** Every crawler may see everything */
    public const string EVERYTHING = "User-agent: *\nDisallow:\n";

    public function __construct(
        private SiteAddress $address,
        private Settings $settings,
    ) {
    }

    /**
     * Without an address, everything is allowed: never "Disallow: /", or a site that didn't set its address would
     * drop out of search.
     */
    public function rules(): string
    {
        $rules = $this->settings->getString(SeoSettings::ROBOTS_RULES);

        // Rules saved before a check that refuses them now are left out, rather than served as they are
        if (null === $this->address->configured() || null !== RobotsRules::violation($rules) || [] === RobotsRules::lines($rules)) {
            return self::EVERYTHING;
        }

        return implode("\n", RobotsRules::lines($rules))."\n";
    }

    /**
     * Whether the rules keep every crawler away from everything. Only when it's certain: rules for one crawler, or
     * anything allowed, aren't.
     */
    public function keepsEveryoneAway(): bool
    {
        $away = false;

        foreach (RobotsRules::lines($this->rules()) as $line) {
            $parts = array_map(trim(...), explode(':', explode('#', $line, 2)[0], 2));
            $value = $parts[1] ?? '';

            switch (strtolower($parts[0])) {
                case 'user-agent':
                    if ('*' !== $value) {
                        return false;
                    }

                    break;
                case 'allow':
                    if ('' !== $value) {
                        return false;
                    }

                    break;
                case 'disallow':
                    $away = $away || \in_array($value, ['/', '/*', '*'], true);
            }
        }

        return $away;
    }
}
