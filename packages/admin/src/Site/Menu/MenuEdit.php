<?php

declare(strict_types=1);

namespace Quire\Admin\Site\Menu;

use Quire\Theme\Navigation\Menu\MenuItem;
use Quire\Theme\Navigation\Menu\MenuTree;

/**
 * One change to a menu, as the editor makes it: add, change, remove or move an entry. Each gives the menu
 * it makes, and leaves what it isn't about as it was, IDs included, so the change count and the undo see
 * exactly that one change.
 *
 * @internal
 */
final readonly class MenuEdit
{
    public const string UP = 'up';

    public const string DOWN = 'down';

    /** Under the entry above it, as the last of those under it */
    public const string IN = 'in';

    /** Out a level: right after the entry it was under */
    public const string OUT = 'out';

    public const array MOVES = [self::UP, self::DOWN, self::IN, self::OUT];

    /**
     * Where the entry is: the entry, the one it's under (null at the top level), its position among those
     * beside it (from 1), how many they are, and its level (from 1).
     *
     * @return array{item: MenuItem, parent: ?MenuItem, position: int, of: int, level: int}|null Null when it isn't in the menu
     */
    public static function locate(MenuTree $tree, string $id): ?array
    {
        return self::search($tree->items, $id, null, 1);
    }

    /**
     * @param list<MenuItem> $items
     *
     * @return array{item: MenuItem, parent: ?MenuItem, position: int, of: int, level: int}|null
     */
    private static function search(array $items, string $id, ?MenuItem $parent, int $level): ?array
    {
        foreach ($items as $index => $item) {
            if ($item->id === $id) {
                return ['item' => $item, 'parent' => $parent, 'position' => $index + 1, 'of' => \count($items), 'level' => $level];
            }

            $found = self::search($item->children, $id, $item, $level + 1);

            if (null !== $found) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The entry added last, at the top level or under another.
     *
     * @param int $depth How many levels the theme draws the menu
     *
     * @throws MenuEditRefusedException when the entry it goes under isn't there, or is as deep as the menu goes
     */
    public static function add(MenuTree $tree, MenuItem $item, ?string $under, int $depth): MenuTree
    {
        if (null === $under) {
            return new MenuTree([...$tree->items, $item]);
        }

        $parent = self::locate($tree, $under) ?? throw new MenuEditRefusedException(MenuEditRefusedException::GONE, $under);

        if ($parent['level'] >= $depth) {
            throw new MenuEditRefusedException(MenuEditRefusedException::TOO_DEEP, $under);
        }

        return new MenuTree(self::mapped($tree->items, $under, static fn (MenuItem $found): array => [self::with($found, children: [...$found->children, $item])]));
    }

    /**
     * Where the entry goes and what it says; the entries under it stay.
     *
     * @param MenuItem::CONTENT|MenuItem::LIST|MenuItem::URL $kind
     *
     * @throws MenuEditRefusedException when it isn't in the menu
     */
    public static function change(MenuTree $tree, string $id, string $kind, string $target, ?string $title): MenuTree
    {
        self::locate($tree, $id) ?? throw new MenuEditRefusedException(MenuEditRefusedException::GONE, $id);

        // The title it was chosen with is noted again on saving, for an entry that goes elsewhere now
        return new MenuTree(self::mapped($tree->items, $id, static fn (MenuItem $found): array => [new MenuItem($found->id, $kind, $target, $title, $found->kind === $kind && $found->target === $target ? $found->seenTitle : null, $found->children)]));
    }

    /**
     * The menu without the entry and those under it.
     *
     * @throws MenuEditRefusedException when it isn't in the menu
     */
    public static function remove(MenuTree $tree, string $id): MenuTree
    {
        self::locate($tree, $id) ?? throw new MenuEditRefusedException(MenuEditRefusedException::GONE, $id);

        return new MenuTree(self::mapped($tree->items, $id, static fn (): array => []));
    }

    /**
     * @param self::UP|self::DOWN|self::IN|self::OUT $direction
     * @param int                                    $depth     How many levels the theme draws the menu
     *
     * @throws MenuEditRefusedException when the entry can't move that way, saying why
     */
    public static function move(MenuTree $tree, string $id, string $direction, int $depth): MenuTree
    {
        $at = self::locate($tree, $id) ?? throw new MenuEditRefusedException(MenuEditRefusedException::GONE, $id);
        $item = $at['item'];
        $index = $at['position'] - 1;
        $siblings = null === $at['parent'] ? $tree->items : $at['parent']->children;

        if (self::OUT === $direction) {
            $parent = $at['parent'] ?? throw new MenuEditRefusedException(MenuEditRefusedException::TOP, $id);

            // Out of the parent, then in right after it
            return new MenuTree(self::mapped($tree->items, $parent->id, static fn (MenuItem $found): array => [
                self::with($found, children: array_values(array_filter($found->children, static fn (MenuItem $child): bool => $child->id !== $item->id))),
                $item,
            ]));
        }

        $moved = match ($direction) {
            self::UP => 0 === $index ? throw new MenuEditRefusedException(MenuEditRefusedException::FIRST, $id) : self::swapped($siblings, $index - 1),
            self::DOWN => $at['position'] === $at['of'] ? throw new MenuEditRefusedException(MenuEditRefusedException::LAST, $id) : self::swapped($siblings, $index),
            self::IN => self::indented($siblings, $index, $at['level'], $depth, $id),
        };

        return null === $at['parent']
            ? new MenuTree($moved)
            : new MenuTree(self::mapped($tree->items, $at['parent']->id, static fn (MenuItem $found): array => [self::with($found, children: $moved)]));
    }

    /**
     * How many levels the entry and those under it take up: 1 for one with none under it.
     */
    public static function height(MenuItem $item): int
    {
        return 1 + ([] === $item->children ? 0 : max(array_map(self::height(...), $item->children)));
    }

    /**
     * @param list<MenuItem> $siblings
     *
     * @return list<MenuItem>
     */
    private static function indented(array $siblings, int $index, int $level, int $depth, string $id): array
    {
        $above = $siblings[$index - 1] ?? throw new MenuEditRefusedException(MenuEditRefusedException::FIRST_UNDER, $id);
        $item = $siblings[$index] ?? throw new MenuEditRefusedException(MenuEditRefusedException::GONE, $id);

        if ($level + self::height($item) > $depth) {
            throw new MenuEditRefusedException(MenuEditRefusedException::TOO_DEEP, $id);
        }

        return [
            ...\array_slice($siblings, 0, $index - 1),
            self::with($above, children: [...$above->children, $item]),
            ...\array_slice($siblings, $index + 1),
        ];
    }

    /**
     * The entries, with the one at $first and the one after it in each other's place.
     *
     * @param list<MenuItem> $items
     *
     * @return list<MenuItem>
     */
    private static function swapped(array $items, int $first): array
    {
        return [...\array_slice($items, 0, $first), ...array_reverse(\array_slice($items, $first, 2)), ...\array_slice($items, $first + 2)];
    }

    /**
     * The entries, with the one of that ID replaced by what the callback gives (none, it, or more).
     *
     * @param list<MenuItem>                     $items
     * @param \Closure(MenuItem): list<MenuItem> $replace
     *
     * @return list<MenuItem>
     */
    private static function mapped(array $items, string $id, \Closure $replace): array
    {
        $mapped = [];

        foreach ($items as $item) {
            array_push($mapped, ...$item->id === $id ? $replace($item) : [self::with($item, children: self::mapped($item->children, $id, $replace))]);
        }

        return $mapped;
    }

    /**
     * @param list<MenuItem> $children
     */
    private static function with(MenuItem $item, array $children): MenuItem
    {
        return new MenuItem($item->id, $item->kind, $item->target, $item->title, $item->seenTitle, $children);
    }
}
