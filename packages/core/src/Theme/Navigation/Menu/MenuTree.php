<?php

declare(strict_types=1);

namespace Quire\Theme\Navigation\Menu;

use Quire\Content\Internal\Row;

/**
 * A menu's entries, in order, as stored: `{"v": 1, "items": [...]}`. Reading one checks it whole, so a
 * stored menu is always one a theme can draw and a visitor can follow without leaving the site unawares:
 *
 * - a link is "https://…", "http://…", "mailto:…", "tel:…" or a path of the site ("/visit"); never one
 *   that goes elsewhere while it looks like a path ("//…", "/\…"), and never with spaces or control
 *   characters in it;
 * - at most {@see MAX_ITEMS} entries, as deep as the theme draws the menu;
 * - no two entries side by side with the same name.
 *
 * @api
 */
final readonly class MenuTree
{
    /** The stored form's version */
    public const int VERSION = 1;

    /** More is a sitemap's job, not a menu's */
    public const int MAX_ITEMS = 200;

    /** How deep a menu goes that no theme declares */
    public const int MAX_DEPTH = 3;

    private const int MAX_TITLE = 200;

    private const int MAX_URL = 2000;

    /**
     * @param list<MenuItem> $items
     */
    public function __construct(
        public array $items = [],
    ) {
    }

    /**
     * Reads a menu from its stored form, or from a plain list of entries (e.g. written by hand for the
     * console). An entry without an ID gets one.
     *
     * @param int $depth How many levels the theme draws
     *
     * @throws InvalidMenuException when it isn't a menu that can be stored, saying why
     */
    public static function fromArray(mixed $data, int $depth = self::MAX_DEPTH): self
    {
        if (\is_array($data) && !array_is_list($data)) {
            if (self::VERSION !== ($data['v'] ?? null) || !\array_key_exists('items', $data)) {
                throw new InvalidMenuException(\sprintf('A menu is {"v": %d, "items": [...]}, or a list of entries.', self::VERSION));
            }

            $data = $data['items'];
        }

        if (!\is_array($data) || !array_is_list($data)) {
            throw new InvalidMenuException('A menu\'s entries are a list.');
        }

        $ids = [];
        $tree = new self(self::entries($data, 1, $depth, $ids, 'The menu'));

        if (\count($ids) > self::MAX_ITEMS) {
            throw new InvalidMenuException(\sprintf('A menu has at most %d entries; this one has %d.', self::MAX_ITEMS, \count($ids)));
        }

        return $tree;
    }

    /**
     * @throws InvalidMenuException when the JSON isn't a menu
     */
    public static function fromJson(string $json, int $depth = self::MAX_DEPTH): self
    {
        try {
            return self::fromArray(json_decode($json, true, 64, \JSON_THROW_ON_ERROR), $depth);
        } catch (\JsonException $e) {
            throw new InvalidMenuException(\sprintf('The menu isn\'t valid JSON: %s.', $e->getMessage()), previous: $e);
        }
    }

    /**
     * Whether the link may be stored, or why not.
     */
    public static function linkProblem(string $url): ?string
    {
        return match (true) {
            '' === $url => 'A link can\'t be empty.',
            \strlen($url) > self::MAX_URL => \sprintf('A link has at most %d characters.', self::MAX_URL),
            1 !== preg_match('//u', $url) || 1 === preg_match('/[\p{Cc}\p{Cf}\p{Z}\s]/u', $url) => 'A link has no spaces or invisible characters in it.',
            str_contains($url, '\\') => 'A link has no backslashes in it.',
            str_starts_with($url, '//') => 'A path of the site starts with one slash: "//…" goes to another site.',
            str_starts_with($url, '/') => null,
            1 === preg_match('~^https?://[^/?#@]+(?:[/?#]|$)~i', $url) => null,
            1 === preg_match('~^(?:mailto|tel):.~i', $url) => null,
            default => 'A link starts with "https://", "http://", "mailto:" or "tel:", or is a path of the site, starting with "/".',
        };
    }

    /**
     * How many entries it has, at every level.
     */
    public function count(): int
    {
        return \count($this->all());
    }

    /**
     * How many levels deep it goes: 0 when it's empty.
     */
    public function depth(): int
    {
        return self::deepest($this->items);
    }

    /**
     * @param list<MenuItem> $items
     */
    private static function deepest(array $items): int
    {
        return [] === $items ? 0 : 1 + max(array_map(static fn (MenuItem $item): int => self::deepest($item->children), $items));
    }

    /**
     * @return list<MenuItem> Every entry, each before those under it
     */
    public function all(): array
    {
        return self::flattened($this->items);
    }

    /**
     * @param list<MenuItem> $items
     *
     * @return list<MenuItem>
     */
    private static function flattened(array $items): array
    {
        $all = [];

        foreach ($items as $item) {
            $all[] = $item;
            array_push($all, ...self::flattened($item->children));
        }

        return $all;
    }

    /**
     * Whether it's the same menu: the same entries, going to the same places, with the same titles. Their IDs,
     * which only tell entries apart while the menu is edited, don't count.
     */
    public function equals(self $other): bool
    {
        return self::withoutIds($this->items) === self::withoutIds($other->items);
    }

    /**
     * @param list<MenuItem> $items
     *
     * @return list<array<int, mixed>>
     */
    private static function withoutIds(array $items): array
    {
        return array_map(static fn (MenuItem $item): array => [$item->kind, $item->target, $item->title, $item->seenTitle, self::withoutIds($item->children)], $items);
    }

    /**
     * @return array{v: int, items: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return ['v' => self::VERSION, 'items' => array_map(static fn (MenuItem $item): array => $item->toArray(), $this->items)];
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param list<mixed>         $entries
     * @param array<string, true> $ids     Every ID read so far
     *
     * @return list<MenuItem>
     */
    private static function entries(array $entries, int $level, int $depth, array &$ids, string $where): array
    {
        if ([] !== $entries && $level > $depth) {
            throw new InvalidMenuException(\sprintf('%s: the theme draws this menu %d level%s deep.', $where, $depth, 1 === $depth ? '' : 's'));
        }

        $items = [];
        $names = [];

        foreach ($entries as $position => $entry) {
            $at = \sprintf('%s, entry %d', $where, $position + 1);
            $item = self::entry($entry, $level, $depth, $ids, $at);
            $name = mb_strtolower($item->title ?? $item->seenTitle ?? '');

            if ('' !== $name && isset($names[$name])) {
                throw new InvalidMenuException(\sprintf('%s: "%s" is in the menu at this level already. Give it another name.', $at, $item->title ?? $item->seenTitle));
            }

            $names[$name] = true;
            $items[] = $item;
        }

        return $items;
    }

    /**
     * @param array<string, true> $ids
     */
    private static function entry(mixed $entry, int $level, int $depth, array &$ids, string $at): MenuItem
    {
        if (!\is_array($entry) || ([] !== $entry && array_is_list($entry))) {
            throw new InvalidMenuException(\sprintf('%s: an entry is an object, e.g. {"target": {"url": "/visit"}, "title": "Visit us"}.', $at));
        }

        $unknown = array_diff(array_map(strval(...), array_keys($entry)), ['id', 'target', 'title', 'seen_title', 'children']);

        if ([] !== $unknown) {
            throw new InvalidMenuException(\sprintf('%s: "%s" is not a known key. Known keys: id, target, title, seen_title, children.', $at, reset($unknown)));
        }

        $id = $entry['id'] ?? self::uuid();

        if (!\is_string($id) || 1 !== preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) || isset($ids[$id])) {
            throw new InvalidMenuException(\sprintf('%s: its "id" must be unique in the menu, up to 64 letters, digits, "-" and "_".', $at));
        }

        $ids[$id] = true;
        $target = $entry['target'] ?? null;

        if (!\is_array($target) || 1 !== \count($target) || !\in_array(array_key_first($target), [MenuItem::CONTENT, MenuItem::LIST, MenuItem::URL], true) || !\is_string(reset($target))) {
            throw new InvalidMenuException(\sprintf('%s: "target" is one of {"content": "<item ID>"}, {"list": "<content type>"} or {"url": "<link>"}.', $at));
        }

        /** @var MenuItem::CONTENT|MenuItem::LIST|MenuItem::URL $kind */
        $kind = array_key_first($target);
        $value = reset($target);
        $problem = match ($kind) {
            MenuItem::CONTENT => Row::isUuid($value) ? null : 'An item is given by its ID.',
            MenuItem::LIST => 1 === preg_match('/^[a-z][a-z0-9_-]*$/', $value) ? null : 'A list is given by its content type\'s ID, e.g. "post".',
            MenuItem::URL => self::linkProblem($value),
        };

        if (null !== $problem) {
            throw new InvalidMenuException(\sprintf('%s: %s', $at, $problem));
        }

        $title = self::title($entry, 'title', $at);

        if (MenuItem::URL === $kind && null === $title) {
            throw new InvalidMenuException(\sprintf('%s: a link needs a "title", what the menu says.', $at));
        }

        $children = $entry['children'] ?? [];

        if (!\is_array($children) || !array_is_list($children)) {
            throw new InvalidMenuException(\sprintf('%s: "children" is a list of entries.', $at));
        }

        return new MenuItem($id, $kind, $value, $title, self::title($entry, 'seen_title', $at), self::entries($children, $level + 1, $depth, $ids, $at));
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private static function title(array $entry, string $key, string $at): ?string
    {
        $title = $entry[$key] ?? null;

        if (null === $title) {
            return null;
        }

        if (!\is_string($title) || '' === trim($title) || mb_strlen(trim($title)) > self::MAX_TITLE || 1 === preg_match('/\p{Cc}/u', $title)) {
            throw new InvalidMenuException(\sprintf('%s: "%s" is text of up to %d characters, on one line.', $at, $key, self::MAX_TITLE));
        }

        return trim($title);
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr(\ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = \chr(\ord($bytes[8]) & 0x3F | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
