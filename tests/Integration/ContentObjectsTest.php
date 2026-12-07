<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\DBAL\Connection;
use Quire\Content\Command\CreateContent;
use Quire\Content\Command\UpdateContent;
use Quire\Content\Command\UpdatePendingRevision;
use Quire\Content\Content;
use Quire\Content\ContentWriter;
use Quire\Content\Exception\InvalidContentException;
use Quire\Content\Revision\PendingRevisionWriter;
use Quire\Content\Revision\RevisionRepository;
use Quire\Content\Status;
use Quire\Settings\Settings;
use Quire\Storage\Internal\GarbageCollector;
use Quire\Storage\ObjectStore;
use Quire\Storage\StoredObject;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The stored files that items, their revisions and their pending changes use are recorded with them, so
 * the collector deletes a file only once nothing uses it. Posts of the fixture extension have a
 * "picture", a field type that holds a storage object.
 */
final class ContentObjectsTest extends KernelTestCase
{
    private Connection $connection;

    private ContentWriter $writer;

    private PendingRevisionWriter $pending;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->writer = self::getContainer()->get(ContentWriter::class);
        $this->pending = self::getContainer()->get(PendingRevisionWriter::class);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testAnItemsFileIsRecordedAndKeptUntilNothingUsesIt(): void
    {
        $file = $this->file('one');
        $post = $this->post($file);

        self::assertSame([['content', 'picture'], ['revision', 'picture']], $this->owners($file), 'The item and its first revision.');

        $this->collect();
        self::assertTrue($this->exists($file), 'A file an item uses is never collected.');

        $this->writer->purge($this->writer->trash($post->id, $post->version)->id);
        $this->collect();
        self::assertFalse($this->exists($file), 'Once the item is gone for good, so is the file.');
    }

    public function testKeptRevisionsKeepTheFilesTheyUsedUntilTheyArePruned(): void
    {
        [$old, $new] = [$this->file('old'), $this->file('new')];
        $post = $this->post($old);
        $post = $this->writer->update(new UpdateContent($post->id, $post->version)->field('picture', ['id' => $new->id]));

        self::assertSame([['content', 'picture'], ['revision', 'picture']], $this->owners($new));
        self::assertSame([['revision', 'picture']], $this->owners($old), 'The item moved on; its first revision still shows the old file.');

        $this->collect();
        self::assertTrue($this->exists($old));

        $restored = $this->writer->restoreRevision($post->id, $this->revisionShowing($post, $old), $post->version);
        self::assertSame(['id' => $old->id], $restored->field('picture'), 'Restoring a revision finds its file.');

        self::getContainer()->get(Settings::class)->set('quire.content.revisions_keep', 1);
        $this->writer->update(new UpdateContent($restored->id, $restored->version)->field('picture', null));
        $this->collect();

        self::assertFalse($this->exists($old), 'Pruned from the kept revisions, the file goes.');
        self::assertFalse($this->exists($new));
    }

    public function testPendingChangesKeepTheirFilesUntilPublishedOrDiscarded(): void
    {
        $post = $this->writer->transition($this->post(null)->id, 1, Status::PUBLISH);
        [$kept, $dropped] = [$this->file('kept'), $this->file('dropped')];

        $change = $this->pending->create($post->id);
        $change = $this->pending->update(new UpdatePendingRevision($change->id, $change->version)->field('picture', ['id' => $dropped->id]));
        self::assertSame([['pending', 'picture']], $this->owners($dropped));

        $change = $this->pending->update(new UpdatePendingRevision($change->id, $change->version)->field('picture', ['id' => $kept->id]));
        self::assertSame([], $this->owners($dropped), 'A file the change no longer uses is no longer recorded for it.');

        $this->collect();
        self::assertFalse($this->exists($dropped));
        self::assertTrue($this->exists($kept));

        $after = $this->writer->publishPendingRevision($change->id, $change->version);
        self::assertSame(['id' => $kept->id], $after->field('picture'));
        self::assertSame([['content', 'picture'], ['revision', 'picture']], $this->owners($kept), 'Published: the item and its revision use it, the change is gone.');

        $other = $this->file('other');
        $change = $this->pending->create($post->id);
        $change = $this->pending->update(new UpdatePendingRevision($change->id, $change->version)->field('picture', ['id' => $other->id]));
        $this->pending->discard($change->id);
        $this->collect();

        self::assertFalse($this->exists($other), 'A discarded change\'s file goes.');
    }

    public function testAValueMustNameAFileThatExists(): void
    {
        foreach (['0190a3c4-0000-7000-8000-000000000000', 'not-an-id', '0190a3c4-0000-7000-8000-000000000000\'::uuid); DROP TABLE x; --'] as $id) {
            try {
                $this->post(null, ['id' => $id]);
                self::fail(\sprintf('"%s" was accepted.', $id));
            } catch (InvalidContentException $e) {
                self::assertSame(['fields.picture' => 'The file doesn\'t exist.'], $e->violations);
            }
        }

        $post = $this->writer->transition($this->post(null)->id, 1, Status::PUBLISH);
        $change = $this->pending->create($post->id);
        $this->expectException(InvalidContentException::class);
        $this->pending->update(new UpdatePendingRevision($change->id, $change->version)->field('picture', ['id' => '0190a3c4-0000-7000-8000-000000000000']));
    }

    public function testTypesWithoutFilesRecordNothing(): void
    {
        $before = $this->references();
        $page = $this->writer->create(new CreateContent('page', 'About'));
        $this->writer->update(new UpdateContent($page->id, $page->version)->title('About us'));

        self::assertSame($before, $this->references());
    }

    private function post(?StoredObject $file, mixed $value = null): Content
    {
        return $this->writer->create(new CreateContent('post', 'Hello', fields: ['picture' => $value ?? ($file instanceof StoredObject ? ['id' => $file->id] : null)]));
    }

    private function file(string $content): StoredObject
    {
        return self::getContainer()->get(ObjectStore::class)->store('quire-fixture-hello', $content.' '.bin2hex(random_bytes(8)), 'text/plain');
    }

    private function collect(): void
    {
        self::getContainer()->get(GarbageCollector::class)->collect(new \DateTimeImmutable('+1 day'));
    }

    private function exists(StoredObject $file): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM quire.storage_object WHERE id = ?', [$file->id]);
    }

    /**
     * @return list<array{string, string}> Kind of owner and field, sorted
     */
    private function owners(StoredObject $file): array
    {
        $rows = array_map(
            static fn (array $row): array => [\is_string($row['owner']) ? $row['owner'] : '', \is_string($row['field']) ? $row['field'] : ''],
            $this->connection->fetchAllAssociative(
                "SELECT CASE WHEN content_id IS NOT NULL THEN 'content' WHEN revision_id IS NOT NULL THEN 'revision' ELSE 'pending' END AS owner, field
                 FROM quire.content_object WHERE object_id = ? ORDER BY 1, 2",
                [$file->id],
            ),
        );

        return array_values(array_unique($rows, \SORT_REGULAR));
    }

    private function revisionShowing(Content $post, StoredObject $file): string
    {
        foreach (self::getContainer()->get(RevisionRepository::class)->forContent($post->id) as $revision) {
            if (['id' => $file->id] === ($revision->fields['picture'] ?? null)) {
                return $revision->id;
            }
        }

        self::fail('No revision shows the file.');
    }

    private function references(): int
    {
        $count = $this->connection->fetchOne('SELECT count(*) FROM quire.content_object');

        return is_numeric($count) ? (int) $count : 0;
    }
}
