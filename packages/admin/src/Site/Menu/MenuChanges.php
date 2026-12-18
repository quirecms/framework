<?php

declare(strict_types=1);

namespace Quire\Admin\Site\Menu;

use Quire\Theme\Navigation\Menu\MenuItem;
use Quire\Theme\Navigation\Menu\MenuTree;

/**
 * How many changes a draft makes to what's published, counted as people make them, by the entries' IDs:
 *
 * - an entry added, changed (where it goes or what it says) or moved under another entry: 1 each;
 * - an entry removed: 1, with those under it;
 * - entries put in another order beside each other: 1 for each list of them.
 *
 * So moving an entry up and back down again counts nothing.
 *
 * @internal
 */
final readonly class MenuChanges
{
    private const string TOP = '';

    public static function count(MenuTree $published, MenuTree $draft): int
    {
        [$before, $beforeOrder] = self::indexed($published);
        [$after, $afterOrder] = self::indexed($draft);
        $count = 0;

        foreach ($after as $id => [$parent, $item]) {
            $was = $before[$id] ?? null;

            if (null === $was) {
                ++$count;

                continue;
            }

            $count += [$item->kind, $item->target, $item->title] === [$was[1]->kind, $was[1]->target, $was[1]->title] ? 0 : 1;
            $count += $parent === $was[0] ? 0 : 1;
        }

        foreach ($before as $id => [$parent]) {
            // Only where the removal starts: those under it went with it
            $count += !isset($after[$id]) && (self::TOP === $parent || isset($after[$parent])) ? 1 : 0;
        }

        foreach ($afterOrder as $parent => $ids) {
            // Entries that were beside each other there before as well, in the order they were in then and now
            $stayed = array_values(array_filter($ids, static fn (string $id): bool => ($before[$id][0] ?? null) === $parent));
            $then = array_values(array_filter($beforeOrder[$parent] ?? [], static fn (string $id): bool => \in_array($id, $stayed, true)));
            $count += $stayed === $then ? 0 : 1;
        }

        return $count;
    }

    /**
     * @return array{array<string, array{string, MenuItem}>, array<string, list<string>>} Each entry with the ID it's under, and the IDs under each, in order
     */
    private static function indexed(MenuTree $tree): array
    {
        $entries = [];
        $order = [];
        $walk = static function (array $items, string $parent) use (&$walk, &$entries, &$order): void {
            foreach ($items as $item) {
                \assert($item instanceof MenuItem);
                $entries[$item->id] = [$parent, $item];
                $order[$parent][] = $item->id;
                $walk($item->children, $item->id);
            }
        };
        $walk($tree->items, self::TOP);

        return [$entries, $order];
    }
}
