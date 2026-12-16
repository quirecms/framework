<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\Admin\Content\EditorState;
use Quire\Content\Content;
use Quire\Content\Revision\PendingRevision;
use Quire\Content\Revision\ReviewState;
use Quire\Content\Revision\Snapshot;
use Quire\Content\Status;

/**
 * Where an item stands, from the item, the user's changes and the time, for every state and the order
 * they're decided in.
 */
final class EditorStateUnitTest extends TestCase
{
    private const string NOW = '2026-12-16 10:00:00+00:00';

    /**
     * @return iterable<string, array{0: \Closure(self): array{?Content, ?PendingRevision, bool, bool}, 1: string, 2: bool, 3: bool}>
     */
    public static function states(): iterable
    {
        yield 'not saved yet' => [static fn (self $t): array => [null, null, false, false], EditorState::NEW, false, false];
        yield 'in the trash, though published' => [static fn (self $t): array => [$t->item(deletedAt: '-1 day'), null, true, false], EditorState::TRASHED, false, false];
        yield 'scheduled' => [static fn (self $t): array => [$t->item(Status::SCHEDULED), null, false, false], EditorState::SCHEDULED, false, false];
        yield 'a draft' => [static fn (self $t): array => [$t->item(Status::DRAFT), null, false, false], EditorState::OFF, false, false];
        yield 'archived' => [static fn (self $t): array => [$t->item(Status::ARCHIVED), null, false, false], EditorState::OFF, false, false];
        yield 'live, but changes are published as they are saved' => [static fn (self $t): array => [$t->item(), null, false, false], EditorState::OFF, false, false];
        yield 'live, nothing of the user\'s' => [static fn (self $t): array => [$t->item(), null, true, false], EditorState::PUBLISHED, false, true];
        yield 'live, changes equal to what visitors see' => [static fn (self $t): array => [$t->item(), $t->pending(), true, false], EditorState::PUBLISHED, false, true];
        yield 'live, with changes' => [static fn (self $t): array => [$t->item(), $t->pending(title: 'Opening times'), true, false], EditorState::CHANGES, true, true];
        yield 'live, only the body\'s format changed' => [static fn (self $t): array => [$t->item(), $t->pending(bodyFormat: 'html'), true, false], EditorState::CHANGES, true, true];
        yield 'live, with changes, and published by someone else since' => [static fn (self $t): array => [$t->item(), $t->pending(title: 'Opening times'), true, true], EditorState::CHANGES, true, true];
        yield 'live, published by someone else since, nothing of the user\'s' => [static fn (self $t): array => [$t->item(), null, true, true], EditorState::CONFLICT, false, true];
    }

    /**
     * @param \Closure(self): array{?Content, ?PendingRevision, bool, bool} $given
     */
    #[DataProvider('states')]
    public function testWhereTheItemStands(\Closure $given, string $state, bool $somethingToPublish, bool $live): void
    {
        [$item, $pending, $changesApply, $liveChanged] = $given($this);

        $editor = EditorState::of($item, $pending, $changesApply, $liveChanged, new \DateTimeImmutable(self::NOW));

        self::assertSame($state, $editor->state);
        self::assertSame($somethingToPublish, $editor->hasSomethingToPublish());
        self::assertSame($live, $editor->isLive());
    }

    public function testOffSaysWhichStatusAndScheduledWhenItGoesLive(): void
    {
        self::assertSame(Status::ARCHIVED, EditorState::of($this->item(Status::ARCHIVED), null, false, false, new \DateTimeImmutable(self::NOW))->status);

        $scheduled = $this->item(Status::SCHEDULED, publishedAt: '+2 days');
        self::assertEquals($scheduled->publishedAt, EditorState::of($scheduled, null, false, false, new \DateTimeImmutable(self::NOW))->goesLive);
    }

    public function testJustNowIsTwoMinutesAfterTheLiveVersionChanged(): void
    {
        $now = new \DateTimeImmutable(self::NOW);
        $justNow = fn (string $updated): bool => EditorState::of($this->item(updatedAt: $updated), null, true, false, $now)->justNow;

        self::assertTrue($justNow('-0 seconds'));
        self::assertTrue($justNow('-120 seconds'));
        self::assertFalse($justNow('-121 seconds'));
        self::assertTrue($justNow('+1 second'), 'The database rounds to whole seconds: a change half a second ago can read as a second ahead.');
        self::assertFalse($justNow('+2 seconds'), 'Further ahead is a clock behind the database\'s, not "just now".');
        self::assertFalse(EditorState::of($this->item(updatedAt: '-10 seconds'), $this->pending(title: 'Opening times'), true, false, $now)->justNow, 'Only a state with nothing new to publish says it.');
    }

    public function item(string $status = Status::PUBLISHED, ?string $deletedAt = null, ?string $publishedAt = '-1 hour', string $updatedAt = '-1 hour'): Content
    {
        $now = new \DateTimeImmutable(self::NOW);

        return new Content(
            id: 'c1', type: 'post', status: $status, locale: 'en', translationGroupId: null, title: 'Hours', slug: 'hours', path: 'hours',
            parentId: null, position: 0, excerpt: 'Short.', body: 'Open daily.', bodyFormat: 'markdown', fields: ['room' => 'A'], authorId: null, version: 3,
            publishedAt: null === $publishedAt ? null : $now->modify($publishedAt), createdAt: $now->modify('-1 day'), updatedAt: $now->modify($updatedAt),
            deletedAt: null === $deletedAt ? null : $now->modify($deletedAt),
        );
    }

    public function pending(string $title = 'Hours', string $bodyFormat = 'markdown'): PendingRevision
    {
        $now = new \DateTimeImmutable(self::NOW);
        $base = Snapshot::of($this->item());

        return new PendingRevision('p1', 'c1', 3, $base, new Snapshot($title, $base->excerpt, $base->body, $bodyFormat, $base->fields), null, ReviewState::Editing, null, 1, $now, $now);
    }
}
