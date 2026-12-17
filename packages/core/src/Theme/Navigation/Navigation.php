<?php

declare(strict_types=1);

namespace Quire\Theme\Navigation;

use Psr\Log\LoggerInterface;
use Quire\Content\Content;
use Quire\Settings\Settings;
use Quire\Theme\Themes;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * The site's menus, for themes: `{% for item in quire_navigation() %}` for the theme's main menu, or
 * `quire_navigation('footer')` for another it declares (see {@see Themes::menus()}). Each menu is read
 * once per request from its provider (the menu people published, else the visible top-level pages), in
 * the page's language, with `current` set for the page being shown and the links that lead to it.
 *
 * @api
 */
final class Navigation implements ResetInterface, RuntimeExtensionInterface
{
    /** The request attribute that holds the item a page shows */
    public const string CONTENT_ATTRIBUTE = '_quire_content';

    /** The main menu's name for a theme that declares no menus */
    public const string MAIN = 'main';

    /** @var array<string, list<NavigationItem>> By menu */
    private array $items = [];

    public function __construct(
        private readonly NavigationProviderInterface $provider,
        private readonly RequestStack $requests,
        private readonly Themes $themes,
        private readonly Settings $settings,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param string|null $menu The menu's name; null for the theme's main menu
     *
     * @return list<NavigationItem> Empty for a menu the theme doesn't declare
     */
    public function items(?string $menu = null): array
    {
        $declared = $this->themes->menus();
        $name = $menu ?? array_key_first($declared) ?? self::MAIN;

        if (isset($this->items[$name])) {
            return $this->items[$name];
        }

        if (!isset($declared[$name]) && ([] !== $declared || self::MAIN !== $name)) {
            $this->logger?->warning('The theme asks for the menu "{menu}", which it doesn\'t declare. Its menus: {menus}.', ['menu' => $name, 'menus' => [] === $declared ? 'none ("main" is the one it gets)' : implode(', ', array_keys($declared))]);

            return $this->items[$name] = [];
        }

        $request = $this->requests->getMainRequest();
        $path = $request?->getPathInfo();
        $shown = $request?->attributes->get(self::CONTENT_ATTRIBUTE);
        $locale = $request?->getLocale() ?? $this->settings->getString('site.locale');

        return $this->items[$name] = $this->marked($this->provider->items($name, $locale), $path, $shown instanceof Content ? $shown : null);
    }

    public function reset(): void
    {
        $this->items = [];
    }

    /**
     * @param list<NavigationItem> $items
     *
     * @return list<NavigationItem>
     */
    private function marked(array $items, ?string $path, ?Content $shown): array
    {
        return array_map(function (NavigationItem $item) use ($path, $shown): NavigationItem {
            $children = $this->marked($item->children, $path, $shown);
            $current = $this->current($item, $path, $shown);

            if (false === $current && array_any($children, static fn (NavigationItem $child): bool => false !== $child->current)) {
                $current = 'section';
            }

            return new NavigationItem($item->title, $item->url, $item->content, $current, $children, $item->external);
        }, $items);
    }

    /**
     * @return 'page'|'section'|false
     */
    private function current(NavigationItem $item, ?string $path, ?Content $shown): string|false
    {
        if ($shown instanceof Content && $item->content instanceof Content) {
            return match (true) {
                $shown->id === $item->content->id => 'page',
                str_starts_with($shown->path.'/', $item->content->path.'/') && $shown->type === $item->content->type => 'section',
                default => false,
            };
        }

        $itemPath = $item->external ? null : parse_url($item->url, \PHP_URL_PATH);

        return \is_string($itemPath) && null !== $path && rtrim($itemPath, '/') === rtrim($path, '/') ? 'page' : false;
    }
}
