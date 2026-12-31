<?php

declare(strict_types=1);

namespace Quire\Admin\Content;

use Psr\Clock\ClockInterface;
use Quire\Action\Exception\ActionDeniedException;
use Quire\Action\Exception\InvalidArgumentsException;
use Quire\Audit\AuditEntry;
use Quire\Audit\AuditLog;
use Quire\Audit\AuditUndo;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Permalink\Permalinks;
use Quire\Content\Status;
use Quire\User\CurrentUser;
use Quire\User\User;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What an action of a content list did, in words, with its undo and, for one item now on the site, its
 * address; and taking it back. The undo is offered only when all of it can be taken back now, and takes
 * back only the person's own changes, while nothing came after them.
 *
 * @internal
 *
 * @phpstan-type Done array{text: string, entries: list<string>, view: ?string}
 */
final readonly class ListChanges
{
    /** What a list's actions record that's taken back here */
    private const array UNDONE_HERE = ['content.transitioned', 'content.trashed', 'content.restored'];

    /** Actions said in their own words; of others, the label and how many */
    private const array SAID = [
        'transition:'.Status::PUBLISH => 'list.did.publish',
        'transition:'.Status::UNPUBLISH => 'list.did.unpublish',
        'trash' => 'list.did.trash',
        'restore' => 'list.did.restore',
    ];

    public function __construct(
        private AuditLog $log,
        private AuditUndo $undo,
        private CurrentUser $users,
        private ContentRepository $content,
        private Permalinks $permalinks,
        private ClockInterface $clock,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param array<string, string> $items The titles of what the action was taken on, by ID
     *
     * @return Done
     */
    public function done(string $action, string $label, array $items): array
    {
        $said = self::SAID[$action] ?? 'list.done';
        $text = $this->translator->trans($said, ['action' => $label, 'count' => \count($items), 'title' => array_first($items) ?? ''], 'quire-admin');
        $item = 1 === \count($items) ? $this->content->find(array_key_first($items)) : null;

        return [
            'text' => $text,
            'entries' => $this->toUndo($items),
            'view' => $item instanceof Content && $item->isPublic($this->clock->now()) && $this->permalinks->hasPage($item) ? $this->permalinks->url($item) : null,
        ];
    }

    /**
     * Takes back what the entries record.
     *
     * @param list<string> $ids
     *
     * @return array{undone: ?string, problems: list<string>}
     *
     * @throws ActionDeniedException when one isn't the person's own change from a list, or they may not take it back
     */
    public function undo(array $ids): array
    {
        $user = $this->users->get();
        $entries = array_values(array_filter(array_map($this->log->get(...), array_unique($ids))));

        foreach ($entries as $entry) {
            if (!$user instanceof User || $user->id !== $entry->actorId || !$this->isTakenBackHere($entry)) {
                throw new ActionDeniedException('content.transition', 'Only your own changes from a content list are undone here.');
            }
        }

        $undone = [];
        $problems = [] === $entries ? [$this->translator->trans('the entry is gone.', [], 'quire-admin')] : [];

        foreach ($entries as $entry) {
            try {
                $this->undo->undo($entry);
                $undone[] = $entry;
            } catch (InvalidArgumentsException $e) {
                $problems[] = implode(' ', $e->errors);
            } catch (\LogicException $e) {
                $problems[] = $e->getMessage();
            }
        }

        return ['undone' => [] === $undone ? null : $this->undoneText($undone), 'problems' => array_values(array_unique($problems))];
    }

    /**
     * @param array<string, string> $items
     *
     * @return list<string> The entries that take back all of it, or none
     */
    private function toUndo(array $items): array
    {
        $entries = [];

        foreach ($this->log->recordedNow() as $entry) {
            if (null !== $entry->subjectId && isset($items[$entry->subjectId]) && $this->isTakenBackHere($entry)) {
                $entries[$entry->subjectId] = $entry;
            }
        }

        return [] !== $items && \count($items) === \count($entries) && \count($entries) === \count($this->undo->undoable($entries))
            ? array_values(array_map(static fn (AuditEntry $entry): string => $entry->id, $entries))
            : [];
    }

    private function isTakenBackHere(AuditEntry $entry): bool
    {
        return 'content' === $entry->subjectType && \in_array($entry->action, self::UNDONE_HERE, true);
    }

    /**
     * @param non-empty-list<AuditEntry> $entries
     */
    private function undoneText(array $entries): string
    {
        $unpublished = array_all($entries, static fn (AuditEntry $entry): bool => 'content.transitioned' === $entry->action && Status::PUBLISHED === ($entry->details['to'] ?? null));

        return $unpublished
            ? $this->translator->trans('list.undid.publish', ['count' => \count($entries), 'title' => $entries[0]->subjectLabel ?? ''], 'quire-admin')
            : $this->translator->trans('{count, plural, one {Undone.} other {# undone.}}', ['count' => \count($entries)], 'quire-admin');
    }
}
