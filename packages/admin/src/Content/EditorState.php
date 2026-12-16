<?php

declare(strict_types=1);

namespace Quire\Admin\Content;

use Quire\Content\Content;
use Quire\Content\Revision\Diff;
use Quire\Content\Revision\PendingRevision;
use Quire\Content\Revision\Snapshot;
use Quire\Content\Status;

/**
 * Where an item stands for the person editing it, worked out once from the item, their own changes and
 * the time: the editor's status line, its short form on phones, what it means, and whether there's
 * anything to publish all come from it, so they never disagree.
 *
 * @internal
 */
final readonly class EditorState
{
    /** Not saved yet */
    public const string NEW = 'new';

    /** In the trash */
    public const string TRASHED = 'trashed';

    /** A status visitors don't see (a draft, archived, or one of the site's own) */
    public const string OFF = 'off';

    /** Scheduled to go live */
    public const string SCHEDULED = 'scheduled';

    /** Live, and the user's changes (if any) are what visitors see already */
    public const string PUBLISHED = 'published';

    /** Live, with changes of the user's that visitors don't see yet */
    public const string CHANGES = 'changes';

    /** Live, published anew by someone else since the user opened it, with nothing of theirs pending */
    public const string CONFLICT = 'conflict';

    /** How long after the live version last changed it's said to be "just now" */
    public const int JUST_NOW_SECONDS = 120;

    private function __construct(
        public string $state,
        /** The item's status (draft, archived, …), for OFF */
        public ?string $status = null,
        /** When it goes live, for SCHEDULED */
        public ?\DateTimeImmutable $goesLive = null,
        /** The live version changed within JUST_NOW_SECONDS, for PUBLISHED */
        public bool $justNow = false,
    ) {
    }

    /**
     * @param bool $changesApply Whether edits to the item are kept as the user's changes until published (PendingChanges::applies)
     * @param bool $liveChanged  Whether someone published since the user opened it or started their changes
     */
    public static function of(?Content $item, ?PendingRevision $pending, bool $changesApply, bool $liveChanged, \DateTimeImmutable $now): self
    {
        return match (true) {
            !$item instanceof Content => new self(self::NEW),
            $item->isTrashed() => new self(self::TRASHED),
            Status::SCHEDULED === $item->status => new self(self::SCHEDULED, goesLive: $item->publishedAt),
            Status::PUBLISHED !== $item->status || !$changesApply => new self(self::OFF, status: $item->status),
            $pending instanceof PendingRevision && !self::nothingNew($item, $pending) => new self(self::CHANGES),
            $liveChanged && !$pending instanceof PendingRevision => new self(self::CONFLICT),
            default => new self(self::PUBLISHED, justNow: self::isJustNow($now->getTimestamp() - $item->updatedAt->getTimestamp())),
        };
    }

    /**
     * Whether a change this many seconds ago is "just now". Up to a second ahead is too: the database keeps
     * whole seconds, rounded, so a change made half a second ago can read as half a second from now.
     */
    private static function isJustNow(int $seconds): bool
    {
        return $seconds >= -1 && $seconds <= self::JUST_NOW_SECONDS;
    }

    /**
     * Whether the user's changes are what visitors see already: publishing them would change nothing
     * (what publishing applies is what a snapshot holds: title, excerpt, body and its format, fields).
     */
    public static function nothingNew(Content $item, PendingRevision $pending): bool
    {
        return Diff::between(Snapshot::of($item), $pending->proposed)->isEmpty();
    }

    /**
     * Whether "Publish changes" would publish something.
     */
    public function hasSomethingToPublish(): bool
    {
        return self::CHANGES === $this->state;
    }

    /**
     * Whether the item is live, so what's edited is kept as changes and published apart.
     */
    public function isLive(): bool
    {
        return \in_array($this->state, [self::PUBLISHED, self::CHANGES, self::CONFLICT], true);
    }
}
