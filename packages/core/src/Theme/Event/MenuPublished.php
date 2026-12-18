<?php

declare(strict_types=1);

namespace Quire\Theme\Event;

/**
 * Dispatched after a menu was published: what visitors saw before and see now, each in its stored form
 * (see {@see \Quire\Theme\Navigation\Menu\MenuTree::toArray()}), or null for the theme's default menu.
 *
 * @api
 */
final readonly class MenuPublished
{
    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public function __construct(
        public string $menu,
        public ?array $before,
        public ?array $after,
        public ?string $actorId,
    ) {
    }
}
