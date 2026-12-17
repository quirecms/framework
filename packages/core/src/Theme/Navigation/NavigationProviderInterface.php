<?php

declare(strict_types=1);

namespace Quire\Theme\Navigation;

/**
 * Where a menu's links come from. Core's default gives the visible top-level pages; the menus people edit
 * in the admin decorate it, and so can an extension. Themes never call it: they read {@see Navigation}.
 *
 * @api
 */
interface NavigationProviderInterface
{
    /**
     * @param string $menu   The menu's name, e.g. "header": one the active theme draws (see
     *                       {@see \Quire\Theme\Themes::menus()}), or {@see Navigation::MAIN} for a theme that declares none
     * @param string $locale The language of the page being shown, e.g. "mk": an item in another language
     *                       stands for its translation in this one
     *
     * @return list<NavigationItem> In order, with their children, `current` not yet set
     */
    public function items(string $menu, string $locale): array;
}
