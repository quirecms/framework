<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\LibraryFixtures;
use App\Tests\Support\OtherSession;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Psr\Container\ContainerInterface;
use Quire\Content\Command\UpdateContent;
use Quire\Content\Command\UpdatePendingRevision;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\ContentWriter;
use Quire\Content\Event\ContentUpdated;
use Quire\Content\Exception\InvalidContentException;
use Quire\Content\Revision\PendingRevisionRepository;
use Quire\Content\Revision\PendingRevisionWriter;
use Quire\Content\Status;
use Quire\Media\FileField;
use Quire\Media\Internal\Library\FileInUseException;
use Quire\Media\Internal\Library\Library;
use Quire\Media\Internal\Library\LibraryFile;
use Quire\Media\Internal\Library\LibraryFiles;
use Quire\Media\Internal\Library\LibraryRefusedException;
use Quire\Media\Internal\Takedown;
use Quire\Storage\ObjectStore;
use Quire\Storage\StorageDisks;
use Quire\Storage\StoredObject;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Quire\User\Role;
use Quire\User\User;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Two people at once: deleting, purging and replacing a file while someone starts to use it. Of the two,
 * one waits for the other and sees what it did. Their work is committed, on connections of their own, and
 * removed after each test.
 */
final class MediaLibraryRaceTest extends ExtensionTestCase
{
    use LibraryFixtures;

    /** What waits longer than this in a test waits for a lock */
    private const string LOCK_TIMEOUT = '300ms';

    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-media', 'quire-fixture-pages', 'quire-fixture-media'];

    private User $grace;

    private KernelInterface $secondKernel;

    /** The second person's services */
    private ContainerInterface $theirs;

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    protected function setUp(): void
    {
        parent::setUp();
        // The other side sees only what's committed
        $this->connection()->rollBack();
        $this->clear();
        $this->grace = $this->createUser('Grace Race', [Role::EDITOR], 'grace-race', 'grace-race@example.net');

        $this->secondKernel = self::createKernel();
        $this->secondKernel->boot();
        $container = $this->secondKernel->getContainer()->get('test.service_container'); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(ContainerInterface::class, $container);
        $this->theirs = $container;
        $this->their(Connection::class)->executeStatement('SET lock_timeout = \''.self::LOCK_TIMEOUT.'\'');
    }

    protected function tearDown(): void
    {
        $theirs = $this->their(Connection::class);

        while ($theirs->isTransactionActive()) {
            $theirs->rollBack();
        }

        $theirs->close();
        $this->secondKernel->shutdown();

        while ($this->connection()->isTransactionActive()) {
            $this->connection()->rollBack();
        }

        $this->clear();
        parent::tearDown();
    }

    public function testADeletionWaitsForASaveThatStartsToUseTheFile(): void
    {
        $photo = $this->inLibrary('photo.png');

        $this->connection()->beginTransaction();
        $this->brochure('Race', ['cover' => $this->valueOf($photo)], $this->grace->id);
        $this->assertWaits(fn () => $this->their(Library::class)->trash($photo->id));
        $this->connection()->commit();

        $this->expectException(FileInUseException::class);
        $this->their(Library::class)->trash($photo->id);
    }

    /**
     * Whichever rule lets the person use the file: it's in the library, or they uploaded it themselves.
     */
    public function testASaveWaitsForADeletionAndIsRefused(): void
    {
        $photo = $this->inLibrary('photo.png');
        $this->uploaded('photo.png', 'cover', $this->grace->id);
        $theirPhoto = $this->inLibrary('photo.webp');

        foreach ([$photo, $theirPhoto] as $file) {
            $this->connection()->beginTransaction();
            $this->service(Library::class)->trash($file->id);
            $save = fn (): Content => $this->their(ContentWriter::class)->create(new \Quire\Content\Command\CreateContent('brochure', 'Race', fields: ['cover' => $this->valueOf($file)], actorId: $this->grace->id));
            $this->assertWaits($save);
            $this->connection()->commit();

            try {
                $save();
                self::fail('The save used a deleted file.');
            } catch (InvalidContentException $e) {
                self::assertStringContainsString('isn\'t in the library any more', $e->violations['fields.cover'] ?? '');
            }
        }
    }

    public function testAPurgeAndAWriteThatNobodyAsksAboutWaitForEachOther(): void
    {
        $photo = $this->trashedLongAgo('photo.png');

        // The console's write first: the purge waits, then finds the use and gives the file back
        $this->connection()->beginTransaction();
        $item = $this->brochure('Race', ['cover' => $this->valueOf($photo)]);
        $this->assertWaits(fn (): int => $this->their(Library::class)->purgeDue());
        $this->connection()->commit();
        self::assertSame(0, $this->their(Library::class)->purgeDue());
        self::assertFalse($this->file($photo)?->isTrashed());

        // The purge first: the write waits until it's done, and uses a file that's there but not in the library
        $this->service(ContentWriter::class)->purge($this->service(ContentWriter::class)->trash($item->id, $item->version)->id);
        $photo = $this->trashedLongAgo('photo.png');
        $this->connection()->beginTransaction();
        self::assertSame(1, $this->service(Library::class)->purgeDue());
        $this->assertWaits(fn (): Content => $this->their(ContentWriter::class)->create(new \Quire\Content\Command\CreateContent('brochure', 'Race', fields: ['cover' => $this->valueOf($photo)])));
        $this->connection()->commit();
        self::assertNull($this->file($photo));
    }

    public function testAPurgeAndASaveOfAnItemsOwnOldFileWaitForEachOther(): void
    {
        $other = $this->inLibrary('photo.webp');
        $photo = $this->inLibrary('photo.png');
        $writer = $this->service(ContentWriter::class);
        $item = $this->brochure('Race', ['cover' => $this->valueOf($photo)]);
        $item = $writer->update(new UpdateContent($item->id, $item->version)->field('cover', $this->valueOf($other)));
        $photo = $this->trashedLongAgo('photo.png');

        $save = fn (): Content => $this->their(ContentWriter::class)->update(new UpdateContent($item->id, $item->version, actorId: $this->grace->id)->field('back', $this->valueOf($photo)));
        $this->connection()->beginTransaction();
        self::assertSame(1, $this->service(Library::class)->purgeDue());
        $this->assertWaits($save);
        $this->connection()->rollBack();

        // The save first: the purge waits, and the file is the library's again
        $this->connection()->beginTransaction();
        $item = $writer->update(new UpdateContent($item->id, $item->version, actorId: $this->grace->id)->field('back', $this->valueOf($photo)));
        $this->assertWaits(fn (): int => $this->their(Library::class)->purgeDue());
        $this->connection()->rollBack();

        self::assertSame(1, $this->service(Library::class)->purgeDue());
        $this->expectException(InvalidContentException::class);
        $this->expectExceptionMessageIsOrContains('Choose the file again');
        $this->their(ContentWriter::class)->update(new UpdateContent($item->id, $item->version - 1, actorId: $this->grace->id)->field('back', $this->valueOf($photo)));
    }

    public function testAnUploadOfTheSameFileAndAPurgeWaitForEachOther(): void
    {
        $photo = $this->trashedLongAgo('photo.png');
        $stored = $this->service(ObjectStore::class)->read($this->service(ObjectStore::class)->find($photo->id) ?? self::fail('No file.'));
        $bytes = (string) stream_get_contents($stored);

        $this->connection()->beginTransaction();
        self::assertSame($photo->id, $this->service(ObjectStore::class)->store(FileField::PUBLIC_DISK, $bytes)->id);
        $this->assertWaits(fn (): int => $this->their(Library::class)->purgeDue());
        $this->connection()->commit();
        self::assertSame(1, $this->their(Library::class)->purgeDue());

        $again = $this->uploaded('photo.png', 'cover', $this->grace->id);
        self::assertSame($photo->id, $again['id'], 'The bytes were still there.');
        self::assertSame('Race', $this->brochure('Race', ['cover' => $again], $this->grace->id)->title);
    }

    public function testAReplacementIncludesAPlaceThatWasSavedMeanwhile(): void
    {
        [$old, $new, $third] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp'), $this->inLibrary('photo.jpg')];
        $first = $this->brochure('Race 1', ['cover' => $this->valueOf($old)]);
        $second = $this->brochure('Race 2', ['cover' => $this->valueOf($third)]);

        $save = OtherSession::start($this->connection(), [
            ['SELECT id FROM quire.content WHERE id = ? FOR UPDATE', [$second->id]],
            ['SELECT object_id FROM quire.media_file WHERE object_id = ? FOR SHARE', [$old->id]],
            ['UPDATE quire.content SET fields = CAST(? AS jsonb), version = version + 1 WHERE id = ?', [json_encode(['cover' => $this->valueOf($old)], \JSON_THROW_ON_ERROR), $second->id]],
            ['UPDATE quire.content_object SET object_id = ? WHERE content_id = ?', [$old->id, $second->id]],
        ]);
        $replaced = $this->service(Library::class)->replace($old->id, $new->id);

        self::assertTrue($save->met(), 'The replacement waited for the save.');
        self::assertCount(2, $replaced->places);
        self::assertSame([$new->id, $new->id], [$this->cover($first), $this->cover($second)]);
    }

    public function testATakedownReachesAnItemThatStartsToUseTheFileMeanwhile(): void
    {
        // Not a file of the library, so only its own row can stop the other side
        $value = $this->uploaded('photo.png', 'cover', $this->grace->id);
        $first = $this->brochure('Race 1', ['cover' => $value], $this->grace->id);
        $second = $this->brochure('Race 2', ['cover' => $this->valueOf($this->inLibrary('photo.webp'))]);
        $id = $value['id'];
        self::assertIsString($id);

        // The takedown looked at the uses twice when it gets to the revision they hold
        $save = OtherSession::start($this->connection(), [
            ['SELECT id FROM quire.content_revision WHERE content_id = ? FOR UPDATE', [$first->id]],
        ], [
            ['UPDATE quire.content SET fields = CAST(? AS jsonb), version = version + 1 WHERE id = ?', [json_encode(['cover' => $value], \JSON_THROW_ON_ERROR), $second->id]],
            ['UPDATE quire.content_object SET object_id = ? WHERE content_id = ?', [$id, $second->id]],
        ]);
        $this->service(Takedown::class)->remove($id, 'consent withdrawn');

        try {
            self::assertTrue($save->met());
        } catch (\RuntimeException $e) {
            // The two wait for each other, and the database may end the save instead of the takedown
            self::assertMatchesRegularExpression('/40P01|23503/', $e->getMessage());
        }

        self::assertNull($this->service(ObjectStore::class)->find($id));
        self::assertNull($this->cover($first));
        self::assertNotSame($id, $this->cover($second), 'It doesn\'t name a file that\'s gone.');
    }

    public function testATakedownKeepsTheBytesOfTheSameFileUploadedAgainMeanwhile(): void
    {
        $id = $this->uploaded('photo.png', 'cover', $this->grace->id)['id'];
        self::assertIsString($id);
        $object = $this->service(ObjectStore::class)->find($id);
        self::assertInstanceOf(StoredObject::class, $object);

        // Their upload found the bytes there, and records them once the takedown's own row is gone
        $upload = OtherSession::start($this->connection(), [
            ['SELECT pg_advisory_xact_lock(?)', [ObjectStore::lockKey($object->disk, $object->key)]],
        ], [
            ['INSERT INTO quire.storage_object (disk, key, size, sha256, mime_type, created_at, stored_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [$object->disk, $object->key, $object->size, $object->sha256, $object->mimeType, '2026-12-26 10:00:00+00', '2026-12-26 10:00:00+00']],
        ]);
        $this->service(Takedown::class)->remove($id, 'consent withdrawn');

        self::assertTrue($upload->met(), 'The takedown waited for the upload.');
        self::assertNull($this->service(ObjectStore::class)->find($id));
        self::assertTrue($this->service(StorageDisks::class)->get($object->disk)->files->fileExists($object->key));
    }

    public function testAListenersDeadlockAfterTheCommitDoesntReplaceTwice(): void
    {
        [$old, $new] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp')];
        $item = $this->brochure('Race', ['cover' => $this->valueOf($old)]);
        $calls = 0;
        $this->service(EventDispatcherInterface::class)->addListener(ContentUpdated::class, static function () use (&$calls): never {
            ++$calls;

            throw new DeadlockException(new class('deadlock detected', '40P01') extends AbstractException {}, null);
        });

        try {
            $this->service(Library::class)->replace($old->id, $new->id);
            self::fail('The listener\'s failure was hidden.');
        } catch (DeadlockException) {
        }

        self::assertSame([1, $new->id, $item->version + 1], [$calls, $this->cover($item), $this->service(ContentRepository::class)->get($item->id)->version]);
        self::assertSame(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.audit_entry WHERE action = \'quire-media.file_replaced\''));
    }

    public function testAReplacementIncludesChangesThatWereStartedMeanwhile(): void
    {
        [$old, $new, $third] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp'), $this->inLibrary('photo.jpg')];
        $item = $this->published('Race', ['cover' => $this->valueOf($old)]);
        $base = ['title' => $item->title, 'excerpt' => null, 'body' => $item->body, 'body_format' => $item->bodyFormat, 'fields' => $item->fields];

        // They chose another cover already, so the changes aren't among the file's uses
        $start = OtherSession::start($this->connection(), [
            ['INSERT INTO quire.content_pending_revision (content_id, base_version, base, title, body, body_format, fields, author_id, created_at, updated_at) VALUES (?, ?, CAST(? AS jsonb), ?, ?, ?, CAST(? AS jsonb), ?, ?, ?)', [$item->id, $item->version, json_encode($base, \JSON_THROW_ON_ERROR), 'Race, better', $item->body, $item->bodyFormat, json_encode(['cover' => $this->valueOf($third)], \JSON_THROW_ON_ERROR), $this->grace->id, '2026-12-25 10:00:00+00', '2026-12-25 10:00:00+00']],
        ]);
        $this->service(Library::class)->replace($old->id, $new->id);
        self::assertTrue($start->met(), 'The replacement waited for the item.');

        $repository = $this->service(PendingRevisionRepository::class);
        $pending = $repository->forContent($item->id)[0];
        self::assertSame($new->id, \is_array($pending->base->fields['cover'] ?? null) ? $pending->base->fields['cover']['id'] : null);
        $item = $this->service(ContentWriter::class)->publishPendingRevision($pending->id, $pending->version);
        self::assertSame(['Race, better', $third->id], [$item->title, $this->cover($item)]);
    }

    public function testAReplacementTheDatabaseEndsIsTriedAgain(): void
    {
        [$old, $new] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp')];
        $item = $this->published('Race', ['cover' => $this->valueOf($old)]);
        $pending = $this->service(PendingRevisionWriter::class)->create($item->id, $this->grace->id);

        // Deleting an item for good locks it, then its changes: the other way round
        $purge = OtherSession::start($this->connection(), [
            ['SELECT id FROM quire.content WHERE id = ? FOR UPDATE', [$item->id]],
        ], [
            // Whoever finds the deadlock is ended: the one that waited first
            ['SET LOCAL deadlock_timeout = \'10s\'', []],
            ['DELETE FROM quire.content_pending_revision WHERE id = ?', [$pending->id]],
        ]);
        $replaced = $this->service(Library::class)->replace($old->id, $new->id);

        self::assertTrue($purge->met());
        self::assertCount(1, $replaced->places, 'The changes are gone, the item is there.');
        self::assertSame($new->id, $this->cover($item));
    }

    public function testReplacingAndPublishingChangesOfTheSameItemWaitForEachOther(): void
    {
        [$old, $new] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp')];
        $item = $this->published('Race', ['cover' => $this->valueOf($old)]);
        $changes = $this->service(PendingRevisionWriter::class);
        $pending = $changes->create($item->id, $this->grace->id);
        $pending = $changes->update(new UpdatePendingRevision($pending->id, $pending->version)->title('Race, better'));

        $this->connection()->beginTransaction();
        $this->service(Library::class)->replace($old->id, $new->id);
        $this->assertWaits(fn (): Content => $this->their(ContentWriter::class)->publishPendingRevision($pending->id, $pending->version));
        $this->connection()->commit();

        $current = $this->their(PendingRevisionRepository::class)->get($pending->id);
        $item = $this->their(ContentWriter::class)->publishPendingRevision($current->id, $current->version);
        self::assertSame(['Race, better', $new->id], [$item->title, $this->cover($item)]);
    }

    public function testAFileDeletedWhileTheOtherIsChosenIsntPutAnywhere(): void
    {
        [$old, $new] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp')];
        $item = $this->brochure('Race', ['cover' => $this->valueOf($old)]);
        $trash = OtherSession::start($this->connection(), [
            ['UPDATE quire.media_file SET trashed_at = ? WHERE object_id = ?', ['2026-12-25 10:00:00+00', $new->id]],
        ]);

        try {
            $this->service(Library::class)->replace($old->id, $new->id);
            self::fail('A deleted file was put in the item.');
        } catch (LibraryRefusedException $e) {
            self::assertStringContainsString('isn\'t in the library any more', $e->getMessage());
        }

        self::assertTrue($trash->met());
        self::assertSame($old->id, $this->cover($item));
    }

    public function testTwoReplacementsThatCrossWaitForEachOther(): void
    {
        [$a, $b] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp')];
        $first = $this->brochure('Race 1', ['cover' => $this->valueOf($a)]);
        $second = $this->brochure('Race 2', ['cover' => $this->valueOf($b)]);

        $this->connection()->beginTransaction();
        $this->service(Library::class)->replace($a->id, $b->id);
        $this->assertWaits(fn () => $this->their(Library::class)->replace($b->id, $a->id));
        $this->connection()->commit();
        self::assertCount(2, $this->their(Library::class)->replace($b->id, $a->id)->places);
        self::assertSame([$a->id, $a->id], [$this->cover($first), $this->cover($second)]);
    }

    private function assertWaits(\Closure $operation): void
    {
        try {
            $operation();
        } catch (DriverException $e) {
            // A lock wait that ran out of time, not a deadlock or anything else
            self::assertSame('55P03', $e->getSQLState(), $e->getMessage());

            return;
        }

        self::fail('It didn\'t wait for the other side.');
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function their(string $id): object
    {
        $service = $this->theirs->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }

    private function trashedLongAgo(string $fixture): LibraryFile
    {
        $file = $this->inLibrary($fixture);
        $this->connection()->executeStatement('UPDATE quire.media_file SET trashed_at = \'2020-01-01 00:00:00+00\' WHERE object_id = ?', [$file->id]);

        return $file;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function published(string $title, array $fields): Content
    {
        $item = $this->brochure($title, $fields);

        return $this->service(ContentWriter::class)->transition($item->id, $item->version, Status::PUBLISH);
    }

    private function file(LibraryFile $file): ?LibraryFile
    {
        return $this->service(LibraryFiles::class)->find($file->id);
    }

    private function cover(Content $item): mixed
    {
        $cover = $this->service(ContentRepository::class)->get($item->id)->fields['cover'] ?? null;

        return \is_array($cover) ? $cover['id'] : null;
    }

    /**
     * Removes everything a test committed, also what its writes caused: the jobs they queued and the audit
     * log's entries. The next tests share this database.
     */
    private function clear(): void
    {
        foreach ([
            'DELETE FROM quire.content WHERE type = \'brochure\'',
            'DELETE FROM quire.media_file',
            'DELETE FROM quire.media_upload',
            'DELETE FROM quire.storage_object WHERE disk IN (\'quire-media\', \'quire-media-private\')',
            'DELETE FROM quire.job',
            'DELETE FROM quire.audit_entry WHERE action LIKE \'quire-media.%\' OR actor_name = \'Grace Race\' OR subject_label LIKE \'Race%\' OR subject_label = \'Grace Race\'',
            'DELETE FROM quire.app_user WHERE username = \'grace-race\'',
        ] as $sql) {
            $this->connection()->executeStatement($sql);
        }
    }
}
