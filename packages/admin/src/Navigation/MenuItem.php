<?php

declare(strict_types=1);

namespace Quire\Admin\Navigation;

use Quire\Admin\Extend\Admin;

/**
 * An entry of the admin menu, as shown to the current user.
 *
 * @api
 */
final readonly class MenuItem
{
    /**
     * @param list<string> $synonyms
     */
    public function __construct(
        public string $id,
        /** Translated */
        public string $label,
        public string $url,
        /** Whether it's the page being shown, or a page below it */
        public bool $current,
        /** Its group in the section "site", one of {@see Admin::SITE_GROUPS}; null above them, and in other sections */
        public ?string $group = null,
        /** Whether it takes a protected permission the user doesn't have: its page says how to get it */
        public bool $locked = false,
        /** Other words that find it, translated like the label */
        public array $synonyms = [],
    ) {
    }
}
