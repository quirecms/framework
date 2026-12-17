<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\DBAL\Connection;
use Quire\Action\Actions;
use Quire\Action\Exception\ActionDeniedException;
use Quire\Audit\AuditEntry;
use Quire\Audit\AuditLog;
use Quire\Audit\AuditQuery;
use Quire\Audit\AuditUndo;
use Quire\Content\Command\CreateContent;
use Quire\Content\Command\UpdateContent;
use Quire\Content\Command\UpdatePendingRevision;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\ContentWriter;
use Quire\Content\Revision\PendingRevisionWriter;
use Quire\Content\Status;
use Quire\Permission\Permissions;
use Quire\User\CreateUser;
use Quire\User\Role;
use Quire\User\User;
use Quire\User\UserWriter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Duplicating an item: a new draft of what the person sees, theirs, recorded once and undone by moving
 * the copy to the trash; only for those who may both create items of the type and see the item.
 */
final class DuplicateContentTest extends KernelTestCase
{
    private Connection $connection;

    private Actions $actions;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->actions = self::getContainer()->get(Actions::class);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testACopyIsADraftOfTheSameItemByWhoeverMadeIt(): void
    {
        $grace = $this->user('Grace', Role::EDITOR);
        $source = $this->published('Opening hours', authorId: $grace->id);
        $ada = $this->user('Ada', Role::EDITOR);
        $this->signIn($ada);

        $copy = $this->duplicate($source);

        self::assertNotSame($source->id, $copy->id);
        self::assertSame(['post', Status::DRAFT, 'Opening hours (copy)', 'opening-hours-copy', $source->locale, $ada->id], [$copy->type, $copy->status, $copy->title, $copy->slug, $copy->locale, $copy->authorId]);
        self::assertSame([$source->body, $source->bodyFormat, $source->excerpt, $source->fields, $source->hasPage, $source->parentId], [$copy->body, $copy->bodyFormat, $copy->excerpt, $copy->fields, $copy->hasPage, $copy->parentId]);
        self::assertNull($copy->translationGroupId, 'A translation of nothing.');

        $again = $this->duplicate($source);
        self::assertSame('opening-hours-copy-2', $again->slug, 'Its slug made unique.');
        self::assertSame('Hours, again', $this->duplicate($source, 'Hours, again')->title, 'The title can be given, e.g. in the admin\'s language.');
    }

    public function testACopyIsOfWhatThePersonSeesTheirOwnChanges(): void
    {
        $ada = $this->user('Ada', Role::EDITOR);
        $this->signIn($ada);
        $source = $this->published('Opening hours');
        $writer = self::getContainer()->get(PendingRevisionWriter::class);
        $pending = $writer->create($source->id, $ada->id);
        $writer->update(new UpdatePendingRevision($pending->id, $pending->version)->title('Opening times')->body('Daily, 9 to 5.', 'html'));

        $copy = $this->duplicate($source);

        self::assertSame(['Opening times (copy)', 'Daily, 9 to 5.', 'html'], [$copy->title, $copy->body, $copy->bodyFormat]);
        self::assertSame('Opening hours', $this->find($source->id)->title, 'The item and its changes stay as they are.');

        // Someone else's changes aren't what this person sees
        $this->signIn($this->user('Grace', Role::EDITOR));
        self::assertSame('Opening hours (copy)', $this->duplicate($source)->title);
    }

    public function testChangesKeptOverAnUnpublishAreNotWhatACopyOfTheDraftShows(): void
    {
        $ada = $this->user('Ada', Role::EDITOR);
        $this->signIn($ada);
        $source = $this->published('Opening hours');
        $pendingWriter = self::getContainer()->get(PendingRevisionWriter::class);
        $pending = $pendingWriter->create($source->id, $ada->id);
        $pendingWriter->update(new UpdatePendingRevision($pending->id, $pending->version)->title('Opening times')->body('Daily, 9 to 5.', 'html'));
        $writer = self::getContainer()->get(ContentWriter::class);
        $draft = $writer->transition($source->id, $this->find($source->id)->version, Status::UNPUBLISH);
        $writer->update(new UpdateContent($draft->id, $draft->version)->title('Winter hours')->body("Closed on Mondays.\n", 'markdown'));

        $copy = $this->duplicate($this->find($source->id));

        self::assertSame(['Winter hours (copy)', "Closed on Mondays.\n"], [$copy->title, $copy->body], 'The draft as the editor shows it, not the changes kept from when it was published.');
        self::assertSame('Winter hours, again', $this->actions->run('content.duplicate', ['content' => $source->id, 'title_format' => '{title}, again'])->title ?? null, 'Only the title\'s form can be given.');
    }

    public function testNotFromTheTrash(): void
    {
        $this->signIn($this->user('Ada', Role::EDITOR));
        $source = $this->published('Opening hours');
        $this->actions->run('content.trash', ['content' => $source->id]);

        self::assertSame('This item is in the trash; restore it first to copy it.', $this->actions->denied('content.duplicate', ['content' => $source->id]));

        $this->signIn($this->user('Mo', Role::MEMBER));
        self::getContainer()->get(Permissions::class)->grant(Role::MEMBER, ['content.post.create']);
        self::assertSame('You may not see this item.', $this->actions->denied('content.duplicate', ['content' => $source->id]), 'Where it is isn\'t told to those who may not see it.');
    }

    public function testItTakesTheRightToCreateAndToSeeTheItem(): void
    {
        $draft = self::getContainer()->get(ContentWriter::class)->create(new CreateContent('post', 'Plans', body: 'Not yet.'));
        $published = $this->published('Opening hours');
        $member = $this->user('Mo', Role::MEMBER);
        $this->signIn($member);

        self::assertSame('You may not create items of this type.', $this->actions->denied('content.duplicate', ['content' => $published->id]));

        self::getContainer()->get(Permissions::class)->grant(Role::MEMBER, ['content.post.create']);
        self::assertNull($this->actions->denied('content.duplicate', ['content' => $published->id]), 'Members see what\'s published.');
        self::assertSame('You may not see this item.', $this->actions->denied('content.duplicate', ['content' => $draft->id]), 'A copy shows what it copies.');

        $this->expectException(ActionDeniedException::class);
        $this->actions->run('content.duplicate', ['content' => $draft->id]);
    }

    public function testItIsRecordedOnceAndUndoneByMovingTheCopyToTheTrash(): void
    {
        $this->signIn($this->user('Ada', Role::EDITOR));
        $source = $this->published('Opening hours');
        $copy = $this->duplicate($source);

        $entries = self::getContainer()->get(AuditLog::class)->find(new AuditQuery(subjectType: 'content', subjectId: $copy->id))->entries;
        self::assertSame(['content.duplicated'], array_map(static fn (AuditEntry $entry): string => $entry->action, $entries), 'One entry, not "created" as well.');
        self::assertSame($source->id, $entries[0]->details['from'] ?? null);

        $undo = self::getContainer()->get(AuditUndo::class);
        self::assertTrue($undo->canUndo($entries[0]));
        $plan = $undo->undo($entries[0]);

        self::assertSame(['content.trash', $copy->id], [$plan->action, $plan->arguments['content']]);
        self::assertTrue($this->find($copy->id)->isTrashed(), 'In the trash, from where it can be restored.');
        self::assertFalse($this->find($source->id)->isTrashed());
        self::assertNull($undo->plan($entries[0]), 'Once.');
    }

    public function testACopyEditedSinceIsNotUndone(): void
    {
        $this->signIn($this->user('Ada', Role::EDITOR));
        $copy = $this->duplicate($this->published('Opening hours'));
        $entry = self::getContainer()->get(AuditLog::class)->find(new AuditQuery(action: 'content.duplicated'), perPage: 1)->entries[0];

        self::getContainer()->get(ContentWriter::class)->update(new UpdateContent($copy->id, $copy->version)->title('Opening hours in winter'));

        self::assertNull(self::getContainer()->get(AuditUndo::class)->plan($entry), 'What was written in it since isn\'t thrown away.');
    }

    private function duplicate(Content $item, ?string $title = null): Content
    {
        $copy = $this->actions->run('content.duplicate', ['content' => $item->id, ...null === $title ? [] : ['title' => $title]]);
        \assert($copy instanceof Content);

        return $copy;
    }

    private function published(string $title, ?string $authorId = null): Content
    {
        $writer = self::getContainer()->get(ContentWriter::class);
        $item = $writer->create(new CreateContent('post', $title, body: "Monday to Friday.\n", excerpt: 'When we\'re open.', authorId: $authorId));

        return $writer->transition($item->id, $item->version, Status::PUBLISH);
    }

    private function find(string $id): Content
    {
        return self::getContainer()->get(ContentRepository::class)->find($id) ?? throw new \LogicException('Gone: '.$id);
    }

    private function user(string $name, string $role): User
    {
        return self::getContainer()->get(UserWriter::class)->create(new CreateUser($name, strtolower($name).'-'.bin2hex(random_bytes(3)).'@example.com', roles: [$role]));
    }

    private function signIn(User $user): void
    {
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }
}
