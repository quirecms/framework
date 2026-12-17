<?php

declare(strict_types=1);

namespace Quire\Theme\Navigation\Menu;

/**
 * A menu as stored: what visitors see (null until it's first published: the theme's default shows), and
 * the draft people edit, if any.
 *
 * @api
 */
final readonly class StoredMenu
{
    /**
     * @param int $version Changes with every write, for {@see Menus::saveDraft()}
     */
    public function __construct(
        public string $name,
        public ?MenuTree $published,
        public ?\DateTimeImmutable $publishedAt,
        public ?string $publishedBy,
        public ?MenuTree $draft,
        public ?\DateTimeImmutable $draftAt,
        public ?string $draftBy,
        public int $version,
        public int $undoable,
    ) {
    }

    /**
     * What editing it starts from: the draft, else what's published, else nothing.
     */
    public function current(): MenuTree
    {
        return $this->draft ?? $this->published ?? new MenuTree();
    }
}
