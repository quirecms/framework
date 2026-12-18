<?php

declare(strict_types=1);

namespace Quire\Theme\Navigation\Menu;

/**
 * One entry of a stored menu, and the entries under it. It goes to a content item (by its ID, so it
 * follows renames and moves), to a content type's list, or to a link.
 *
 * @api
 */
final readonly class MenuItem
{
    public const string CONTENT = 'content';

    public const string LIST = 'list';

    public const string URL = 'url';

    /**
     * @param string                             $id        Stable while the menu is edited, e.g. to move the entry
     * @param self::CONTENT|self::LIST|self::URL $kind
     * @param string                             $target    The item's ID, the type's ID, or the link
     * @param string|null                        $title     What it says; null to follow the item's title (or the type's name)
     * @param string|null                        $seenTitle The item's title when it was chosen, to name it once it's gone
     * @param list<MenuItem>                     $children
     */
    public function __construct(
        public string $id,
        public string $kind,
        public string $target,
        public ?string $title = null,
        public ?string $seenTitle = null,
        public array $children = [],
    ) {
    }

    /**
     * @return array{id: string, target: array<string, string>, title: ?string, seen_title: ?string, children: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'target' => [$this->kind => $this->target],
            'title' => $this->title,
            'seen_title' => $this->seenTitle,
            'children' => array_map(static fn (self $child): array => $child->toArray(), $this->children),
        ];
    }
}
