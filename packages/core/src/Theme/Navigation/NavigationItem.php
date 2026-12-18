<?php

declare(strict_types=1);

namespace Quire\Theme\Navigation;

use Quire\Content\Content;

/**
 * One link of a menu: what it says, where it goes, the links under it, and whether it's the page being
 * shown or leads to it (`current`: "page", "section" when the page shown is below it or under one of its
 * children, or false).
 *
 * @api
 */
final readonly class NavigationItem
{
    /**
     * @param 'page'|'section'|false $current
     * @param list<NavigationItem>   $children The links under it, in order
     * @param bool                   $external Whether it leaves the site, e.g. for a theme to mark it
     */
    public function __construct(
        public string $title,
        public string $url,
        public ?Content $content = null,
        public string|false $current = false,
        public array $children = [],
        public bool $external = false,
    ) {
    }
}
