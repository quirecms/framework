<?php

declare(strict_types=1);

namespace Quire\Admin\Site\Menu;

use Psr\Clock\ClockInterface;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Permalink\Permalinks;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Theme\Navigation\Menu\MenuItem;
use Quire\Theme\Navigation\Menu\MenuTree;
use Quire\Translation\Labels;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A menu's entries as the editor shows them: what each is called, where it goes, the moves it can make,
 * and, when visitors won't see it, why, by the rules the site draws it by: an item only when it's public
 * and has a page, a list only when its type has a list at an address.
 *
 * @internal
 */
final readonly class MenuRows
{
    public function __construct(
        private ContentRepository $content,
        private ContentTypeRegistry $types,
        private Permalinks $permalinks,
        private Labels $labels,
        private ClockInterface $clock,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param int $depth How many levels the theme draws the menu
     *
     * @return list<array<string, mixed>> Each with id, name, target, external, flag, moves (up, down, in, out), level, position, of, parent, children
     */
    public function rows(MenuTree $tree, int $depth): array
    {
        return $this->built($tree->items, $this->items($tree), $depth, 1, null);
    }

    /**
     * The items the menu's entries go to, in one query.
     *
     * @return array<string, Content> By ID
     */
    public function items(MenuTree $tree): array
    {
        return $this->content->findMany(array_map(static fn (MenuItem $item): string => $item->target, array_filter($tree->all(), static fn (MenuItem $item): bool => MenuItem::CONTENT === $item->kind)));
    }

    /**
     * What the entry is called in the menu: its own title, else its item's or its list's.
     *
     * @param array<string, Content> $items
     */
    public function name(MenuItem $entry, array $items = []): string
    {
        if (null !== $entry->title) {
            return $entry->title;
        }

        return match ($entry->kind) {
            MenuItem::CONTENT => ($items[$entry->target] ?? $this->content->find($entry->target))->title ?? $entry->seenTitle ?? $entry->target,
            MenuItem::LIST => $this->types->has($entry->target) ? $this->labels->type($this->types->get($entry->target), plural: true) : $entry->target,
            default => $entry->target,
        };
    }

    /**
     * @param list<MenuItem>         $entries
     * @param array<string, Content> $items
     *
     * @return list<array<string, mixed>>
     */
    private function built(array $entries, array $items, int $depth, int $level, ?string $parent): array
    {
        $rows = [];
        $last = \count($entries) - 1;

        foreach ($entries as $index => $entry) {
            $name = $this->name($entry, $items);
            $rows[] = [
                'id' => $entry->id,
                'name' => $name,
                'kind' => $entry->kind,
                'target' => $this->target($entry, $items),
                'external' => MenuItem::URL === $entry->kind && !str_starts_with($entry->target, '/'),
                'flag' => $this->flag($entry, $items),
                'moves' => [
                    MenuEdit::UP => $index > 0,
                    MenuEdit::DOWN => $index < $last,
                    MenuEdit::IN => $index > 0 && $level + MenuEdit::height($entry) <= $depth,
                    MenuEdit::OUT => $level > 1,
                ],
                'level' => $level,
                'position' => $index + 1,
                'of' => $last + 1,
                'parent' => $parent,
                // Entries can go under it while it isn't as deep as the menu goes
                'takes_children' => $level < $depth,
                'children' => $this->built($entry->children, $items, $depth, $level + 1, $name),
            ];
        }

        return $rows;
    }

    /**
     * @param array<string, Content> $items
     */
    private function target(MenuItem $entry, array $items): string
    {
        $item = $items[$entry->target] ?? null;

        return match ($entry->kind) {
            MenuItem::CONTENT => $this->translator->trans('{type} “{title}”', [
                'type' => $item instanceof Content && $this->types->has($item->type) ? $this->labels->type($this->types->get($item->type)) : $this->translator->trans('Item', [], 'quire-admin'),
                'title' => $item->title ?? $entry->seenTitle ?? $entry->target,
            ], 'quire-admin'),
            MenuItem::LIST => $this->translator->trans('The list of {type}', ['type' => $this->types->has($entry->target) ? $this->labels->type($this->types->get($entry->target), plural: true) : $entry->target], 'quire-admin'),
            default => $entry->target,
        };
    }

    /**
     * Why visitors won't see the entry, or null when they will.
     *
     * @param array<string, Content> $items
     */
    private function flag(MenuItem $entry, array $items): ?string
    {
        if (MenuItem::LIST === $entry->kind) {
            if (!$this->types->has($entry->target)) {
                return $this->translator->trans('The content type “{type}” is gone: it’s hidden from the menu.', ['type' => $entry->target], 'quire-admin');
            }

            return null === $this->permalinks->listingPath($entry->target)
                ? $this->translator->trans('{type} have no list at an address: it’s hidden from the menu until they have one.', ['type' => $this->labels->type($this->types->get($entry->target), plural: true)], 'quire-admin')
                : null;
        }

        if (MenuItem::CONTENT !== $entry->kind) {
            return null;
        }

        $item = $items[$entry->target] ?? null;
        $title = $item->title ?? $entry->seenTitle ?? $entry->target;

        return match (true) {
            !$item instanceof Content => $this->translator->trans('“{title}” was deleted: it’s hidden from the menu.', ['title' => $title], 'quire-admin'),
            $item->isTrashed() => $this->translator->trans('“{title}” is in the trash: it’s hidden from the menu until it’s restored.', ['title' => $title], 'quire-admin'),
            !$item->isPublic($this->clock->now()) => $this->translator->trans('“{title}” isn’t published: it’s hidden from the menu until it is.', ['title' => $title], 'quire-admin'),
            !$this->types->has($item->type) || !$this->permalinks->hasPage($item) => $this->translator->trans('“{title}” has no page of its own: it’s hidden from the menu.', ['title' => $title], 'quire-admin'),
            default => null,
        };
    }
}
