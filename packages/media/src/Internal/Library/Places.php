<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

use Quire\Content\Action\ContentAccess;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Says where a file is used: the titles of items the person may open, and a number for the others, so the
 * library tells nobody about others' drafts.
 *
 * @internal
 */
final readonly class Places
{
    /** Titles in one sentence, before "and more" */
    private const int TITLES = 5;

    public function __construct(
        private ContentRepository $content,
        private ContentAccess $access,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * E.g. "“Annual report”, “Contact” and 2 you can't open".
     *
     * @param list<string> $contentIds
     * @param bool         $operator   Whether it's for the console, which may see every title
     */
    public function named(array $contentIds, bool $operator = false): string
    {
        $contentIds = array_values(array_unique($contentIds));
        $open = array_filter($this->content->findMany($contentIds), fn (Content $item): bool => $operator || $this->access->mayEdit($item));
        $titles = array_map(static fn (Content $item): string => '“'.$item->title.'”', \array_slice(array_values($open), 0, self::TITLES));
        $rest = array_filter([
            0 < ($more = \count($open) - \count($titles)) ? $this->translator->trans('{count} more', ['count' => $more], 'quire-media') : null,
            0 < ($closed = \count($contentIds) - \count($open)) ? $this->translator->trans('{count} you can\'t open', ['count' => $closed], 'quire-media') : null,
        ], \is_string(...));

        return implode(', ', [...$titles, ...$rest]);
    }
}
