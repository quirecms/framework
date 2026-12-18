<?php

declare(strict_types=1);

namespace Quire\Theme\Navigation\Internal;

use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Permalink\Permalinks;
use Quire\Content\Type\ContentTypeDefinition;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Theme\Navigation\Menu\MenuItem;
use Quire\Theme\Navigation\Menu\Menus;
use Quire\Theme\Navigation\Menu\MenuTree;
use Quire\Theme\Navigation\Menu\StoredMenu;
use Quire\Theme\Navigation\NavigationItem;
use Quire\Theme\Navigation\NavigationPreview;
use Quire\Theme\Navigation\NavigationProviderInterface;
use Quire\Translation\Labels;

/**
 * The menus people published, around the provider it decorates: a menu never published is that
 * provider's (the top-level pages), and one published empty stays empty.
 *
 * An entry for an item shows its translation in the page's language when it has one that visitors can
 * see, else the item itself. One whose item visitors can't see (a draft, in the trash, deleted, without a
 * page of its own), or whose list is gone, isn't shown, and the entries under it take its place. While
 * someone previews the drafts, they see each menu's draft.
 *
 * @internal
 */
final readonly class StoredMenus implements NavigationProviderInterface
{
    public function __construct(
        private NavigationProviderInterface $inner,
        private Menus $menus,
        private NavigationPreview $preview,
        private ContentRepository $content,
        private ContentTypeRegistry $types,
        private Permalinks $permalinks,
        private Labels $labels,
    ) {
    }

    public function items(string $menu, string $locale): array
    {
        $stored = $this->menus->find($menu);
        $tree = $stored instanceof StoredMenu ? ($this->preview->active() ? $stored->draft ?? $stored->published : $stored->published) : null;

        if (!$tree instanceof MenuTree) {
            return $this->inner->items($menu, $locale);
        }

        $shown = $this->shown($tree, $locale);

        return $this->built($tree->items, $shown);
    }

    /**
     * The item each entry shows, by the ID it gives: its translation in the language, or itself, when
     * visitors can see it and it has a page.
     *
     * @return array<string, Content>
     */
    private function shown(MenuTree $tree, string $locale): array
    {
        $ids = array_values(array_unique(array_map(static fn (MenuItem $item): string => $item->target, array_filter($tree->all(), static fn (MenuItem $item): bool => MenuItem::CONTENT === $item->kind))));
        $types = array_keys($this->types->all());

        if ([] === $ids || [] === $types) {
            return [];
        }

        $targets = $this->content->findMany($ids);
        $groups = array_values(array_unique(array_filter(array_map(static fn (Content $item): ?string => $item->locale === $locale ? null : $item->translationGroupId, $targets), static fn (?string $group): bool => null !== $group)));
        $visible = $this->content->query(...$types)->where('id', 'in', $ids)->whereSql(...$this->permalinks->pageCondition())->get();
        $translations = [] === $groups ? [] : $this->content->query(...$types)->where('translation_group_id', 'in', $groups)->locale($locale)->whereSql(...$this->permalinks->pageCondition())->get();
        $byId = [];
        $byGroup = [];

        foreach ($visible as $item) {
            $byId[$item->id] = $item;
        }

        foreach ($translations as $translation) {
            $byGroup[$translation->translationGroupId ?? ''] ??= $translation;
        }

        $shown = [];

        foreach ($targets as $id => $target) {
            $item = $target->locale !== $locale && null !== $target->translationGroupId ? $byGroup[$target->translationGroupId] ?? null : null;
            $item ??= $byId[$id] ?? null;

            if ($item instanceof Content) {
                $shown[$id] = $item;
            }
        }

        return $shown;
    }

    /**
     * @param list<MenuItem>         $entries
     * @param array<string, Content> $shown
     *
     * @return list<NavigationItem>
     */
    private function built(array $entries, array $shown): array
    {
        $items = [];

        foreach ($entries as $entry) {
            $children = $this->built($entry->children, $shown);
            $item = match ($entry->kind) {
                MenuItem::CONTENT => isset($shown[$entry->target]) ? new NavigationItem($entry->title ?? $shown[$entry->target]->title, $this->permalinks->url($shown[$entry->target]), $shown[$entry->target], children: $children) : null,
                MenuItem::LIST => $this->listItem($entry, $children),
                default => new NavigationItem((string) $entry->title, $entry->target, children: $children, external: !str_starts_with($entry->target, '/')),
            };

            // One that can't be shown makes way for the entries under it.
            array_push($items, ...$item instanceof NavigationItem ? [$item] : $children);
        }

        return $items;
    }

    /**
     * @param list<NavigationItem> $children
     */
    private function listItem(MenuItem $entry, array $children): ?NavigationItem
    {
        $type = $this->types->has($entry->target) ? $this->types->get($entry->target) : null;

        if (!$type instanceof ContentTypeDefinition || null === $this->permalinks->listingPath($type->id)) {
            return null;
        }

        return new NavigationItem($entry->title ?? $this->labels->type($type, plural: true), $this->permalinks->listingUrl($type->id), children: $children);
    }
}
