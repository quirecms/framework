<?php

declare(strict_types=1);

namespace Quire\Theme\Navigation\Menu;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Quire\Clock\Instant;
use Quire\Content\ContentRepository;
use Quire\Content\Internal\Row;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Theme\Event\MenuPublished;
use Quire\Theme\Navigation\ThemeMenu;
use Quire\Theme\Themes;

/**
 * The site's stored menus, by name: the one visitors see and the draft people edit.
 *
 * Changes go into the draft, which everyone who edits the menu shares: each change names the version it
 * was made on, and one made on an older version is refused rather than merged. Each change can be undone,
 * newest first, by whoever made it. Publishing (the action "navigation.publish") replaces what visitors
 * see in one write, and is recorded in the audit log, where it can be undone.
 *
 * @api
 */
final readonly class Menus
{
    /** How many changes of a draft can be undone */
    public const int UNDO_DEPTH = 50;

    private const string COLUMNS = 'name, published, published_at, published_by, draft, draft_at, draft_by, draft_history, version';

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private EventDispatcherInterface $events,
        private Themes $themes,
        private ContentRepository $content,
        private ContentTypeRegistry $types,
    ) {
    }

    public function find(string $name): ?StoredMenu
    {
        $row = $this->connection->fetchAssociative(\sprintf('SELECT %s FROM quire.navigation_menu WHERE name = ?', self::COLUMNS), [$name]);

        return false === $row ? null : $this->hydrate($row);
    }

    /**
     * @return array<string, StoredMenu> By name
     */
    public function all(): array
    {
        $menus = [];

        foreach ($this->connection->fetchAllAssociative(\sprintf('SELECT %s FROM quire.navigation_menu ORDER BY name', self::COLUMNS)) as $row) {
            $menu = $this->hydrate($row);
            $menus[$menu->name] = $menu;
        }

        return $menus;
    }

    /**
     * The stored menus a theme doesn't draw: they're kept, and show again with a theme that draws a menu
     * of the same name.
     *
     * @param string|null $theme The theme's ID; null for the active theme
     *
     * @return list<StoredMenu>
     */
    public function notShownBy(?string $theme): array
    {
        $drawn = $this->themes->menus($theme);

        return array_values(array_filter($this->all(), static fn (StoredMenu $menu): bool => !isset($drawn[$menu->name]) && ($menu->published instanceof MenuTree || $menu->draft instanceof MenuTree)));
    }

    /**
     * Checks a menu against what it refers to and the theme that draws it, and notes each item's title, to
     * name it if it's deleted later.
     *
     * @throws InvalidMenuException when an entry goes to an item or a type that doesn't exist, or the
     *                              menu is deeper than the theme draws it
     */
    public function checked(string $name, MenuTree $tree): MenuTree
    {
        if (1 !== preg_match('/^[a-z][a-z0-9_]{0,31}$/', $name)) {
            throw new InvalidMenuException(\sprintf('"%s" isn\'t a menu\'s name: up to 32 lowercase letters, digits and underscores, starting with a letter.', $name));
        }

        $declared = $this->themes->menus()[$name] ?? null;
        $depth = $declared->depth ?? MenuTree::MAX_DEPTH;

        // Said as what it is, e.g. when undoing a publish made under a theme that drew the menu deeper
        if ($declared instanceof ThemeMenu && $tree->depth() > $depth) {
            throw new InvalidMenuException(\sprintf('The theme in use draws the %s menu %d level%s deep, and this one is %d levels deep. Move its entries up a level first, or use a theme that draws it deeper.', $declared->label, $depth, 1 === $depth ? '' : 's', $tree->depth()));
        }

        $items = $this->content->findMany(array_map(static fn (MenuItem $item): string => $item->target, array_filter($tree->all(), static fn (MenuItem $item): bool => MenuItem::CONTENT === $item->kind)));

        return MenuTree::fromArray(new MenuTree($this->noted($tree->items, $items))->toArray(), $depth);
    }

    /**
     * @param list<MenuItem>                        $entries
     * @param array<string, \Quire\Content\Content> $items   The items they go to, by ID
     *
     * @return list<MenuItem>
     */
    private function noted(array $entries, array $items): array
    {
        $noted = [];

        foreach ($entries as $item) {
            $seen = $item->seenTitle;

            if (MenuItem::CONTENT === $item->kind) {
                $found = $items[$item->target] ?? null;

                if (null === $found && null === $seen) {
                    throw new InvalidMenuException(\sprintf('No item has the ID "%s".', $item->target));
                }

                $seen = $found->title ?? $seen;
            } elseif (MenuItem::LIST === $item->kind && !$this->types->has($item->target)) {
                throw new InvalidMenuException(\sprintf('No content type is called "%s".', $item->target));
            }

            $noted[] = new MenuItem($item->id, $item->kind, $item->target, $item->title, $seen, $this->noted($item->children, $items));
        }

        return $noted;
    }

    /**
     * Saves a change to the menu's draft: the draft becomes the tree, and the one it replaces can be
     * brought back with {@see undo()}.
     *
     * @param int $version The menu's version the change was made on: 0 for a menu never stored
     *
     * @throws InvalidMenuException when the menu can't be stored
     * @throws StaleMenuException   when the draft changed since that version
     */
    public function saveDraft(string $name, MenuTree $tree, int $version, ?string $actorId): StoredMenu
    {
        $tree = $this->checked($name, $tree);

        return $this->connection->transactional(function () use ($name, $tree, $version, $actorId): StoredMenu {
            $this->claim($name);
            $menu = $this->locked($name);

            if (($menu->version ?? 0) !== $version) {
                throw new StaleMenuException('Someone changed this menu since you opened it. Reload it to see what changed; nothing was saved.');
            }

            $history = $this->history($name);
            $history[] = ['by' => $actorId, 'draft' => $menu?->draft?->toArray()];

            $this->write($name, [
                'draft' => $tree->toJson(),
                'draft_at' => $this->clock->now()->format(Instant::SQL),
                'draft_by' => $actorId,
                'draft_history' => json_encode(\array_slice($history, -self::UNDO_DEPTH), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            ]);

            return $this->find($name) ?? throw new \LogicException('The menu was just saved.');
        });
    }

    /**
     * Takes back the newest change of the menu's draft, when the person made it: nobody's change is
     * skipped, and nobody takes back another's.
     *
     * @return StoredMenu|null Null when there's nothing to undo
     *
     * @throws StaleMenuException when the newest change is someone else's
     */
    public function undo(string $name, ?string $actorId): ?StoredMenu
    {
        return $this->connection->transactional(function () use ($name, $actorId): ?StoredMenu {
            $this->locked($name);
            $history = $this->history($name);
            $last = array_pop($history);

            if (null === $last) {
                return null;
            }

            if (($last['by'] ?? null) !== $actorId) {
                throw new StaleMenuException('Someone changed this menu after you: undo isn\'t possible here.');
            }

            $this->write($name, [
                'draft' => \is_array($last['draft'] ?? null) ? json_encode($last['draft'], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) : null,
                'draft_at' => $this->clock->now()->format(Instant::SQL),
                'draft_by' => $actorId,
                'draft_history' => json_encode($history, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            ]);

            return $this->find($name);
        });
    }

    /**
     * Makes the tree what visitors see, or the theme's default with null. Run it through the action
     * "navigation.publish", which checks who may and records it. A draft that is what's published now is
     * done with; another (e.g. one begun since a publish that is being undone) is kept.
     *
     * @return bool Whether anything changed: false when visitors see this already
     *
     * @internal
     *
     * @throws InvalidMenuException when the menu can't be stored
     */
    public function publish(string $name, ?MenuTree $tree, ?string $actorId): bool
    {
        $tree = $tree instanceof MenuTree ? $this->checked($name, $tree) : null;

        $before = $this->connection->transactional(function () use ($name, $tree, $actorId): false|MenuTree|null {
            $this->claim($name);
            $menu = $this->locked($name);
            $before = $menu?->published;

            if ($before === $tree || ($before instanceof MenuTree && $tree instanceof MenuTree && $before->equals($tree))) {
                return false;
            }

            $done = $tree instanceof MenuTree && $menu?->draft instanceof MenuTree && $menu->draft->equals($tree);
            $this->write($name, [
                'published' => $tree?->toJson(),
                'published_at' => $this->clock->now()->format(Instant::SQL),
                'published_by' => $actorId,
                ...$done ? ['draft' => null, 'draft_at' => null, 'draft_by' => null, 'draft_history' => '[]'] : [],
            ]);

            return $before;
        });

        if (false === $before) {
            return false;
        }

        $this->events->dispatch(new MenuPublished($name, $before?->toArray(), $tree?->toArray(), $actorId));

        return true;
    }

    /**
     * Makes sure the menu has a row to lock, as one never stored (version 0) until the transaction commits:
     * a second first change waits for it, then finds the version moved on, rather than both passing as the
     * first and the later overwriting the earlier.
     */
    private function claim(string $name): void
    {
        $this->connection->executeStatement('INSERT INTO quire.navigation_menu (name) VALUES (?) ON CONFLICT (name) DO NOTHING', [$name]);
    }

    /**
     * The menu, locked until the transaction ends; null when it isn't stored yet.
     */
    private function locked(string $name): ?StoredMenu
    {
        $row = $this->connection->fetchAssociative(\sprintf('SELECT %s FROM quire.navigation_menu WHERE name = ? FOR UPDATE', self::COLUMNS), [$name]);

        return false === $row ? null : $this->hydrate($row);
    }

    /**
     * @return list<array{by: ?string, draft: ?array<mixed>}>
     */
    private function history(string $name): array
    {
        $json = $this->connection->fetchOne('SELECT draft_history FROM quire.navigation_menu WHERE name = ?', [$name]);
        $history = \is_string($json) ? json_decode($json, true, flags: \JSON_THROW_ON_ERROR) : [];

        $read = [];

        foreach (\is_array($history) ? $history : [] as $change) {
            if (\is_array($change)) {
                $by = $change['by'] ?? null;
                $draft = $change['draft'] ?? null;
                $read[] = ['by' => \is_string($by) ? $by : null, 'draft' => \is_array($draft) ? $draft : null];
            }
        }

        return $read;
    }

    /**
     * @param array<string, string|null> $values
     */
    private function write(string $name, array $values): void
    {
        $columns = array_keys($values);
        $this->connection->executeStatement(
            \sprintf(
                'INSERT INTO quire.navigation_menu (name, %s, version) VALUES (?, %s, 1) ON CONFLICT (name) DO UPDATE SET %s, version = quire.navigation_menu.version + 1',
                implode(', ', $columns),
                implode(', ', array_fill(0, \count($columns), '?')),
                implode(', ', array_map(static fn (string $column): string => $column.' = EXCLUDED.'.$column, $columns)),
            ),
            [$name, ...array_values($values)],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): StoredMenu
    {
        $row = new Row($row);
        $tree = static function (?string $json): ?MenuTree {
            try {
                return null === $json ? null : MenuTree::fromJson($json);
            } catch (InvalidMenuException) {
                // Stored by a version that allowed it: treated as never stored rather than breaking every page.
                return null;
            }
        };
        $history = json_decode($row->string('draft_history'), true, flags: \JSON_THROW_ON_ERROR);

        return new StoredMenu(
            $row->string('name'),
            $tree($row->nullableString('published')),
            $row->nullableDate('published_at'),
            $row->nullableString('published_by'),
            $tree($row->nullableString('draft')),
            $row->nullableDate('draft_at'),
            $row->nullableString('draft_by'),
            $row->int('version'),
            \is_array($history) ? \count($history) : 0,
        );
    }
}
