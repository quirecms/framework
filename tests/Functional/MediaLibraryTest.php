<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\LibraryFixtures;
use Quire\Action\Actions;
use Quire\Action\Exception\ActionDeniedException;
use Quire\Content\Check\CheckResults;
use Quire\Content\Check\ContentChecker;
use Quire\Content\Command\UpdateContent;
use Quire\Content\Command\UpdatePendingRevision;
use Quire\Content\Content;
use Quire\Content\ContentFiles;
use Quire\Content\ContentFileWriter;
use Quire\Content\ContentRepository;
use Quire\Content\ContentWriter;
use Quire\Content\Event\ContentUpdated;
use Quire\Content\Exception\InvalidContentException;
use Quire\Content\File\Exception\FileNotReplacedException;
use Quire\Content\File\ReplaceObstacle;
use Quire\Content\ManagedContent;
use Quire\Content\Revision\PendingRevisionRepository;
use Quire\Content\Revision\PendingRevisionWriter;
use Quire\Content\Revision\ReviewState;
use Quire\Content\Revision\Revision;
use Quire\Content\Revision\RevisionRepository;
use Quire\Content\Revision\Verdict;
use Quire\Content\Status;
use Quire\Media\Internal\Action\ActionRefusedException;
use Quire\Media\Internal\Library\AltTexts;
use Quire\Media\Internal\Library\FileInUseException;
use Quire\Media\Internal\Library\Library;
use Quire\Media\Internal\Library\LibraryFile;
use Quire\Media\Internal\Library\LibraryFiles;
use Quire\Media\Internal\Library\LibraryRefusedException;
use Quire\Media\Internal\Takedown;
use Quire\Media\Internal\Twig\MediaRuntime;
use Quire\Storage\ObjectStore;
use Quire\Storage\StorageDisks;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Quire\User\Role;
use Quire\User\User;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The media library: files several items use, entered by an explicit step, deleted only when nothing uses
 * them, and replaced everywhere at once or nowhere.
 */
final class MediaLibraryTest extends ExtensionTestCase
{
    use ClockSensitiveTrait;
    use LibraryFixtures;

    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-media', 'quire-fixture-pages', 'quire-fixture-media', 'quire-fixture-managed'];

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testAFileOfTheLibraryIsUsedByOthersThanWhoUploadedIt(): void
    {
        $photo = $this->inLibrary('photo.png');
        $grace = $this->createUser('Grace Hopper', [Role::EDITOR]);

        $item = $this->brochure('Spring', ['cover' => $this->valueOf($photo)], $grace->id);

        self::assertSame($photo->id, $this->fileIn($item, 'cover'));
    }

    public function testAFieldTakesFromTheLibraryOnlyWhatItMay(): void
    {
        $grace = $this->createUser('Grace Hopper', [Role::EDITOR]);
        $photo = $this->inLibrary('photo.png');
        $pdf = $this->inLibrary('doc.pdf', 'handout', 'terms.pdf');
        $writer = $this->service(ContentWriter::class);
        $publication = $this->content('publication', 'Report')->create();

        // A private field, and one that may withhold its file, whatever the item says now
        foreach (['notes' => $pdf, 'pdf' => $pdf] as $field => $file) {
            $this->assertInvalid('fields.'.$field, 'Choose the file again', static fn () => $writer->update(new UpdateContent($publication->id, $publication->version, actorId: $grace->id)->field($field, ['id' => $file->id, 'name' => $file->name, 'type' => $file->type, 'size' => $file->size])));
        }

        // A type the field doesn't take, disguised as one it does
        $this->assertInvalid('fields.back', 'Choose the file again', fn (): Content => $this->brochure('Disguised', ['cover' => $this->valueOf($photo), 'back' => $this->valueOf($photo, ['id' => $pdf->id])], $grace->id));

        // One that isn't in the library
        $secret = $this->uploaded('photo.webp', 'cover');
        $this->assertInvalid('fields.cover', 'Choose the file again', fn (): Content => $this->brochure('Copied ID', ['cover' => $secret], $grace->id));
    }

    public function testOnlyFilesOfOpenFieldsEnterTheLibraryAndOnlyByTheirRoute(): void
    {
        $this->actAs($grace = $this->createUser('Grace Hopper', [Role::EDITOR]));
        $actions = $this->service(Actions::class);
        $notes = $this->uploaded('doc.pdf', 'notes', $grace->id, 'publication', 'terms.pdf');
        $publication = $this->content('publication', 'Report')->fields(['notes' => $notes, 'pdf' => $notes, 'gated' => false])->create();

        foreach (['notes', 'pdf'] as $field) {
            $this->assertActionRefused('not everyone may see them', static fn () => $actions->run('quire-media.add', ['content' => $publication->id, 'field' => $field]));
        }

        $brochure = $this->brochure('Spring', ['cover' => $this->uploaded('photo.png', 'cover'), 'sketch' => $this->uploaded('photo.webp', 'sketch'), 'handout' => $this->uploaded('doc.pdf', 'handout', name: 'terms.pdf')]);
        $this->assertActionRefused('not everyone may see them', static fn () => $actions->run('quire-media.add', ['content' => $brochure->id, 'field' => 'sketch']));
        $this->assertActionRefused('There\'s no file', static fn () => $actions->run('quire-media.add', ['content' => $brochure->id, 'field' => 'back']));

        // The same PDF, by its own open field: allowed, and nothing says it's somewhere private too
        self::assertSame($notes['id'], $this->fileIn($brochure, 'handout'), 'The same bytes are the same stored file.');
        $file = $actions->run('quire-media.add', ['content' => $brochure->id, 'field' => 'handout']);
        self::assertInstanceOf(LibraryFile::class, $file);
        self::assertSame([$notes['id'], 'terms.pdf'], [$file->id, $file->name]);
        self::assertSame([], $this->assertAudited('quire-media.file_added', $file->id)->details);

        // Again: it's the same file, not a second one
        $actions->run('quire-media.add', ['content' => $brochure->id, 'field' => 'handout']);
        self::assertCount(1, $this->audited('quire-media.file_added'));
    }

    public function testAFileEntersFromChangesThatArentPublishedYet(): void
    {
        $grace = $this->createUser('Grace Hopper', [Role::EDITOR]);
        $item = $this->published('Spring', ['cover' => $this->uploaded('photo.png', 'cover')]);
        $changes = $this->service(PendingRevisionWriter::class);
        $pending = $changes->create($item->id, $grace->id);
        $new = $this->uploaded('photo.webp', 'back', $grace->id);
        $changes->update(new UpdatePendingRevision($pending->id, $pending->version)->field('back', $new));

        $this->actAs($grace);
        $actions = $this->service(Actions::class);
        $this->assertActionRefused('There\'s no file', static fn () => $actions->run('quire-media.add', ['content' => $item->id, 'field' => 'back']));
        $file = $actions->run('quire-media.add', ['content' => $item->id, 'field' => 'back', 'pending_revision' => $pending->id]);
        self::assertInstanceOf(LibraryFile::class, $file);
        self::assertSame($new['id'], $file->id);

        $this->actAs($this->createUser('Mel', [Role::MEMBER]));
        $this->expectException(ActionDeniedException::class);
        $actions->run('quire-media.add', ['content' => $item->id, 'field' => 'back', 'pending_revision' => $pending->id]);
    }

    public function testAFileInUseIsntDeletedWhateverUsesIt(): void
    {
        $library = $this->service(Library::class);
        $writer = $this->service(ContentWriter::class);
        $changes = $this->service(PendingRevisionWriter::class);
        [$photo, $other] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp')];

        $draft = $this->brochure('Draft', ['cover' => $this->valueOf($photo)]);
        self::assertSame([$draft->id], $this->usedBy($photo));

        $writer->trash($draft->id, $draft->version);
        self::assertSame([$draft->id], $this->usedBy($photo), 'An item in the trash can come back, with its file.');
        $writer->purge($draft->id);

        $live = $this->published('Live', ['cover' => $this->valueOf($other)]);
        $pending = $changes->create($live->id);
        $pending = $changes->update(new UpdatePendingRevision($pending->id, $pending->version)->field('cover', $this->valueOf($photo)));
        self::assertSame([$live->id], $this->usedBy($photo), 'Changes that wait to be published.');
        $changes->discard($pending->id);

        $object = $this->service(ObjectStore::class)->find($photo->id);
        self::assertNotNull($object);
        $pasted = $this->brochure('Pasted', ['cover' => $this->valueOf($other)], body: 'Look: ![]('.$this->service(ObjectStore::class)->url($object).')');
        self::assertSame([$pasted->id], $this->usedBy($photo), 'Its address in a text.');
        $writer->update(new UpdateContent($pasted->id, $pasted->version)->body('Gone'));

        // Only kept revisions have it now
        self::assertTrue($library->trash($photo->id)->isTrashed());
        $this->assertAudited('quire-media.file_trashed', $photo->id);
        self::assertFalse($library->restore($photo->id)->isTrashed());
        $this->assertAudited('quire-media.file_restored', $photo->id);
    }

    public function testNotUsedIsExactlyWhatAPlainScanOfTheContentFinds(): void
    {
        $files = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp'), $this->inLibrary('photo.jpg'), $this->inLibrary('anim.gif')];
        mt_srand(20261225);

        for ($i = 0; $i < 25; ++$i) {
            // The last file is used only by old revisions, if at all
            $pick = fn (): array => $this->valueOf($files[mt_rand(0, 2)]);
            $item = $this->published('Item '.$i, ['cover' => 0 === $i % 9 ? $this->valueOf($files[3]) : $pick(), ...0 === $i % 3 ? ['back' => $pick()] : []]);
            $item = $this->service(ContentWriter::class)->update(new UpdateContent($item->id, $item->version)->field('cover', $pick()));

            if (0 === $i % 4) {
                $pending = $this->service(PendingRevisionWriter::class)->create($item->id);
                $this->service(PendingRevisionWriter::class)->update(new UpdatePendingRevision($pending->id, $pending->version)->field('back', 0 === $i % 8 ? null : $pick()));
            }

            if (0 === $i % 5) {
                $this->service(ContentWriter::class)->trash($item->id, $item->version);
            }
        }

        $places = $this->connection()->fetchFirstColumn('SELECT fields::text FROM quire.content UNION ALL SELECT fields::text FROM quire.content_pending_revision');
        $uses = $this->service(ContentFiles::class)->uses(array_map(static fn (LibraryFile $file): string => $file->id, $files));

        foreach ($files as $file) {
            self::assertCount(array_sum(array_map(static fn (mixed $fields): int => substr_count(\is_string($fields) ? $fields : '', $file->id), $places)), $uses[$file->id], $file->name);
        }

        self::assertSame([], $uses[$files[3]->id]);
        self::assertNotSame([], $uses[$files[0]->id]);
    }

    public function testADeletedFileCantBeChosenButAnItemsOwnComesBackWithIt(): void
    {
        $grace = $this->createUser('Grace Hopper', [Role::EDITOR]);
        $library = $this->service(Library::class);
        $writer = $this->service(ContentWriter::class);
        [$photo, $other] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp')];
        $item = $this->brochure('Had it', ['cover' => $this->valueOf($photo)]);
        $item = $writer->update(new UpdateContent($item->id, $item->version)->field('cover', $this->valueOf($other)));
        $library->trash($photo->id);

        $this->assertInvalid('fields.cover', '“photo.png” isn\'t in the library any more', fn (): Content => $this->brochure('Late', ['cover' => $this->valueOf($photo)], $grace->id));

        // Its own old revision has it: restored, the file leaves the trash
        $writer->restoreRevision($item->id, $this->firstRevision($item)->id, $item->version, $grace->id);
        self::assertFalse($this->libraryFile($photo)->isTrashed());
        $this->assertAudited('quire-media.file_back_in_use', $photo->id);
    }

    public function testAnUploadCountsOnlyWhenItsNewerThanTheDeletion(): void
    {
        $grace = $this->createUser('Grace Hopper', [Role::EDITOR]);
        self::mockTime(new \DateTimeImmutable('2026-12-25 10:00:00+00:00'));
        $photo = $this->inLibrary('photo.png');
        $mine = $this->uploaded('photo.png', 'cover', $grace->id);
        self::assertSame($photo->id, $mine['id']);

        // Rounded to a second, the upload may look as late as the deletion
        $this->service(Library::class)->trash($photo->id);
        $this->assertInvalid('fields.cover', 'isn\'t in the library any more', fn (): Content => $this->brochure('Same second', ['cover' => $mine], $grace->id));

        self::mockTime('+10 seconds');
        $this->assertInvalid('fields.cover', 'isn\'t in the library any more', fn (): Content => $this->brochure('Uploaded before', ['cover' => $mine], $grace->id));

        $this->uploaded('photo.png', 'cover', $grace->id);
        $this->brochure('Uploaded again', ['cover' => $mine], $grace->id);
        self::assertFalse($this->libraryFile($photo)->isTrashed());
    }

    public function testTheTrashIsEmptiedAfterItsDaysAndOldRevisionsLetGo(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-25 10:00:00+00:00'));
        $library = $this->service(Library::class);
        $writer = $this->service(ContentWriter::class);
        [$photo, $other, $used] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp'), $this->inLibrary('photo.jpg')];
        $item = $this->brochure('Had it', ['cover' => $this->valueOf($photo)]);
        $item = $writer->update(new UpdateContent($item->id, $item->version)->field('cover', $this->valueOf($other)));

        $library->trash($photo->id);
        self::mockTime('+20 days');
        $library->restore($photo->id);
        $library->trash($photo->id);
        self::mockTime('+20 days');
        self::assertSame(0, $library->purgeDue(), 'Deleted again: its days start again.');

        // In use although it's in the trash, which nothing but the database's own hand can do here
        $this->connection()->executeStatement('UPDATE quire.media_file SET trashed_at = \'2026-01-01 00:00:00+00\' WHERE object_id = ?', [$used->id]);
        $this->brochure('Uses it', ['cover' => $this->valueOf($other)]);
        $this->connection()->executeStatement('INSERT INTO quire.content_object (content_id, field, object_id) VALUES (?, \'back\', ?)', [$item->id, $used->id]);

        self::mockTime('+11 days');
        self::assertSame(1, $library->purgeDue());
        self::assertSame(0, $library->purgeDue());
        self::assertNull($this->service(LibraryFiles::class)->find($photo->id));
        self::assertSame([], $this->service(ContentFiles::class)->references($photo->id)->items);
        self::assertNotNull($this->service(ObjectStore::class)->find($photo->id), 'The bytes are the collector\'s to delete, later.');
        self::assertFalse($this->libraryFile($used)->isTrashed(), 'A file in use is never purged: it goes back.');
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function collected(): iterable
    {
        yield 'before the bytes are collected' => [false];
        yield 'after' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('collected')]
    public function testAnOldRevisionIsRestoredWithoutItsDeletedFileOnEveryPath(bool $collected): void
    {
        $grace = $this->createUser('Grace Hopper', [Role::EDITOR]);
        $writer = $this->service(ContentWriter::class);
        $changes = $this->service(PendingRevisionWriter::class);
        [$photo, $other] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp')];

        $optional = $this->brochure('First title', ['cover' => $this->valueOf($other), 'back' => $this->valueOf($photo)]);
        $optional = $writer->update(new UpdateContent($optional->id, $optional->version)->title('Second title')->field('back', null));
        $required = $this->published('Needs a cover', ['cover' => $this->valueOf($photo)]);
        $required = $writer->update(new UpdateContent($required->id, $required->version)->field('cover', $this->valueOf($other)));
        $this->purge($photo, $collected);

        $old = $this->firstRevision($optional);
        self::assertSame(['back' => 'back'], $this->service(ContentFiles::class)->gone($old));

        // Into the item
        $optional = $writer->restoreRevision($optional->id, $old->id, $optional->version, $grace->id);
        self::assertSame(['First title', null, $other->id], [$optional->title, $this->fileIn($optional, 'back'), $this->fileIn($optional, 'cover')]);

        // On the command line, which says so
        $command = new CommandTester(new Application(self::$kernel ?? throw new \LogicException('No kernel.'))->find('quire:content:revisions'));
        self::assertSame(0, $command->execute(['id' => $optional->id, '--restore' => $old->id]));
        self::assertStringContainsString('The file in "back" was deleted, so it\'s empty.', (string) preg_replace('/\s+/', ' ', $command->getDisplay()));

        // Into new changes, and into changes that exist: also a required one, to choose another there
        $old = $this->firstRevision($required);
        $pending = $changes->create($required->id, $grace->id, fromRevision: $old->id);
        self::assertArrayNotHasKey('cover', $pending->proposed->fields);
        $pending = $changes->restoreRevision($pending->id, $pending->version, $old->id);
        self::assertArrayNotHasKey('cover', $pending->proposed->fields);
        $this->assertInvalid('fields.cover', 'required', static fn () => $writer->publishPendingRevision($pending->id, $pending->version));

        $this->assertInvalid('fields.cover', 'was deleted', static fn () => $writer->restoreRevision($required->id, $old->id, $required->version, $grace->id));
    }

    public function testTheAdminSaysWhichFieldIsEmptyInARestoredRevision(): void
    {
        $this->signIn();
        $photo = $this->inLibrary('photo.png');
        $item = $this->brochure('Spring', ['cover' => $this->valueOf($this->inLibrary('photo.webp')), 'back' => $this->valueOf($photo)]);
        $item = $this->service(ContentWriter::class)->update(new UpdateContent($item->id, $item->version)->field('back', null));
        $this->purge($photo, false);

        $crawler = $this->client->request('GET', '/admin/content/brochure/'.$item->id.'/history?revision='.$this->firstRevision($item)->id);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action$="/restore"]')->first()->form(['revision' => $this->firstRevision($item)->id]);
        $this->client->submit($form);
        $this->client->followRedirect();

        self::assertSelectorTextContains('body', 'The old version is restored.');
        self::assertSelectorTextContains('body', 'The file in “back” was deleted, so it\'s empty.');
    }

    public function testTheLibrarysAltTextIsShownWhereAUseHasNoneInItsLanguage(): void
    {
        $library = $this->service(Library::class);
        $photo = $this->inLibrary('photo.png');
        $alt = fn (Content $item): ?string => $this->service(MediaRuntime::class)->file($item, 'cover')['alt'] ?? null;
        $flagged = fn (Content $item): bool => [] !== array_filter($this->service(ContentChecker::class)->check($item)->results, static fn (object $result): bool => 'quire-media.alt-text' === $result->check);

        $none = $this->brochure('None', ['cover' => $this->valueOf($photo)]);
        $own = $this->brochure('Own', ['cover' => $this->valueOf($photo, ['alt' => 'Our boat'])]);
        $decorative = $this->brochure('Decorative', ['cover' => $this->valueOf($photo, ['alt' => ''])]);
        $german = $this->service(ContentWriter::class)->create(new \Quire\Content\Command\CreateContent('brochure', 'Deutsch', locale: 'de', fields: ['cover' => $this->valueOf($photo)]));
        self::assertTrue($flagged($none));
        self::assertNotSame([], $this->service(CheckResults::class)->for($none)->results);

        $library->describe($photo->id, alt: ['en' => ' A lake at dusk ']);
        $this->runJobs();

        self::assertSame(['A lake at dusk', 'Our boat', '', null], array_map($alt, [$none, $own, $decorative, $german]));
        self::assertSame([false, false, false, true], array_map($flagged, [$none, $own, $decorative, $german]), 'What is checked is what is shown.');
        self::assertSame([], $this->service(CheckResults::class)->for($none)->results, 'The stored result follows, though the item has no new version.');

        self::assertSame([$none->id], array_map(static fn (\Quire\Content\File\FileUse $use): string => $use->contentId, $this->service(AltTexts::class)->relyingOn($photo->id, 'en')));
        self::assertSame([], $library->describe($photo->id, alt: ['en' => ''])->alt);
        self::assertTrue($flagged($none));

        $this->expectException(LibraryRefusedException::class);
        $library->describe($this->inLibrary('doc.pdf', 'handout')->id, alt: ['en' => 'A PDF']);
    }

    public function testReplacingAFilePutsTheOtherInEveryPlace(): void
    {
        $this->signIn('editor');
        [$old, $new] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp')];
        $writer = $this->service(ContentWriter::class);
        $changes = $this->service(PendingRevisionWriter::class);
        $draft = $this->brochure('Draft', ['cover' => $this->valueOf($old, ['alt' => 'The old photo']), 'back' => $this->valueOf($old, ['alt' => ''])]);
        $live = $this->published('Live', ['cover' => $this->valueOf($old)]);
        $trashed = $writer->trash(($t = $this->brochure('Trashed', ['cover' => $this->valueOf($old)]))->id, $t->version);

        // Changes that keep it, approved; that chose another; and that removed it
        $keeps = $changes->create($live->id, $this->createUser('Ada Lovelace', [Role::EDITOR])->id);
        $keeps = $changes->update(new UpdatePendingRevision($keeps->id, $keeps->version)->title('Live, better')->field('back', $this->valueOf($old)));
        $changes->review($keeps->id, $keeps->version, Verdict::Approve);
        $third = $this->inLibrary('photo.jpg');
        $chose = $changes->create($live->id, $this->createUser('Mary Jackson', [Role::EDITOR])->id);
        $chose = $changes->update(new UpdatePendingRevision($chose->id, $chose->version)->field('cover', $this->valueOf($third)));
        $changes->review($chose->id, $chose->version, Verdict::Approve);

        $heard = [];
        $this->service(EventDispatcherInterface::class)->addListener(ContentUpdated::class, static function (ContentUpdated $event) use (&$heard): void {
            $heard[] = $event->content->title;
        });

        $this->service(Actions::class)->run('quire-media.replace', ['file' => $old->id, 'with' => $new->id]);

        $after = $this->item($draft);
        self::assertSame(['id' => $new->id, 'name' => 'photo.webp', 'type' => 'image/webp', 'size' => $new->size, 'width' => $new->width, 'height' => $new->height], $this->sortedLike($after->fields['cover']), 'A text about the old photo isn\'t about the new one.');
        self::assertSame('', \is_array($after->fields['back'] ?? null) ? $after->fields['back']['alt'] ?? null : null, 'Decorative stays so.');
        self::assertCount(2, $this->service(RevisionRepository::class)->forContent($draft->id));
        self::assertSame($new->id, $this->fileIn($this->item($live), 'cover'));
        self::assertSame($old->id, $this->fileIn($this->item($trashed), 'cover'), 'An item in the trash keeps it.');
        sort($heard);
        self::assertSame(['Draft', 'Live'], $heard);

        $pending = $this->service(PendingRevisionRepository::class);
        self::assertSame([ReviewState::InReview, ReviewState::Approved], [$pending->get($keeps->id)->state, $pending->get($chose->id)->state], 'Approved again only what changed.');

        // One entry, for all of it
        $entry = $this->assertAudited('quire-media.file_replaced', $old->id);
        self::assertSame([$new->id, 5], [$entry->details['with'] ?? null, \count((array) ($entry->details['places'] ?? []))]);
        self::assertSame([$keeps->id], $entry->details['back_in_review'] ?? null);
        self::assertCount(1, (array) ($entry->details['in_trash'] ?? []));
        self::assertSame([], $this->audited('content.updated'));

        // Published later, nothing conflicts
        $live = $writer->publishPendingRevision($chose->id, $pending->get($chose->id)->version);
        self::assertSame($third->id, $this->fileIn($live, 'cover'));
        $live = $writer->publishPendingRevision($keeps->id, $pending->get($keeps->id)->version);
        self::assertSame(['Live, better', $third->id, $new->id], [$live->title, $this->fileIn($live, 'cover'), $this->fileIn($live, 'back')]);

        // The one in the trash still holds it
        self::assertSame([$trashed->id], $this->usedBy($old));
    }

    public function testAFileIsReplacedEverywhereOrNowhere(): void
    {
        $library = $this->service(Library::class);
        $writer = $this->service(ContentWriter::class);
        [$old, $new] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp')];
        $first = $this->brochure('First', ['cover' => $this->valueOf($old)]);
        $described = $this->published('Described', ['cover' => $this->valueOf($old, ['alt' => 'A lake'])]);
        $this->setSetting(ContentChecker::LEVELS_SETTING, ['quire-media.alt-text' => 'error']);
        $heard = 0;
        $this->service(EventDispatcherInterface::class)->addListener(ContentUpdated::class, static function () use (&$heard): void {
            ++$heard;
        });

        // The old text goes, and the new image has none
        $this->assertObstacles([[ReplaceObstacle::INVALID, $described->id]], static fn () => $library->replace($old->id, $new->id));
        self::assertSame([$old->id, $first->version, 0], [$this->fileIn($this->item($first), 'cover'), $this->item($first)->version, $heard]);
        self::assertSame([], $this->audited('quire-media.file_replaced'));

        $library->describe($new->id, alt: ['en' => 'A lake at dusk']);

        // A text with the old address in it
        $object = $this->service(ObjectStore::class)->find($old->id);
        self::assertNotNull($object);
        $pasted = $this->brochure('Pasted', ['cover' => $this->valueOf($new)], body: '![]('.$this->service(ObjectStore::class)->url($object).')');
        $this->assertObstacles([[ReplaceObstacle::ADDRESS, $pasted->id]], static fn () => $library->replace($old->id, $new->id));
        $writer->update(new UpdateContent($pasted->id, $pasted->version)->body(''));

        // Changes to published items need approval
        $this->setSetting(ContentWriter::APPROVAL_SETTING, true);
        $this->assertObstacles([[ReplaceObstacle::LOCKED, $described->id]], static fn () => $library->replace($old->id, $new->id));
        $this->setSetting(ContentWriter::APPROVAL_SETTING, false);

        // A field that takes images, not PDFs; a file that's deleted; the file itself
        $pdf = $this->inLibrary('doc.pdf', 'handout');
        $this->assertObstacles([[ReplaceObstacle::FIELD, $first->id], [ReplaceObstacle::FIELD, $described->id]], static fn () => $library->replace($old->id, $pdf->id));
        $gone = $this->inLibrary('photo.jpg');
        $library->trash($gone->id);

        foreach ([$gone->id => 'isn\'t in the library any more', $old->id => 'Choose another file', '7c0e2b8a-1d3f-4e5a-9b6c-8d7e6f5a4b3c' => 'isn\'t in the library'] as $with => $message) {
            try {
                $library->replace($old->id, $with);
                self::fail('Replaced with '.$with);
            } catch (LibraryRefusedException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        $library->replace($old->id, $new->id);
        self::assertSame($new->id, $this->fileIn($this->item($described), 'cover'));
    }

    public function testAnItemItsExtensionKeepsStopsAReplacement(): void
    {
        [$old, $new] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp')];
        $first = $this->brochure('First', ['cover' => $this->valueOf($old)]);
        $synced = $this->service(ManagedContent::class)->write('quire-fixture-managed', fn (): Content => $this->content('synced_doc', 'Install')->create());
        $this->connection()->executeStatement('INSERT INTO quire.content_object (content_id, field, object_id) VALUES (?, \'file\', ?)', [$synced->id, $old->id]);

        $this->assertObstacles([[ReplaceObstacle::LOCKED, $synced->id]], fn () => $this->service(Library::class)->replace($old->id, $new->id));
        self::assertSame($old->id, $this->fileIn($this->item($first), 'cover'));
    }

    public function testAFieldTheTypeNoLongerHasStopsAReplacement(): void
    {
        [$old, $new] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp')];
        $first = $this->brochure('First', ['cover' => $this->valueOf($old)]);
        $former = $this->brochure('Former', ['cover' => $this->valueOf($new)]);
        $this->connection()->executeStatement('UPDATE quire.content SET fields = fields || CAST(? AS jsonb) WHERE id = ?', [json_encode(['former' => $this->valueOf($old)], \JSON_THROW_ON_ERROR), $former->id]);
        $this->connection()->executeStatement('INSERT INTO quire.content_object (content_id, field, object_id) VALUES (?, \'former\', ?)', [$former->id, $old->id]);

        $this->assertObstacles([[ReplaceObstacle::LOCKED, $former->id]], fn () => $this->service(Library::class)->replace($old->id, $new->id));
        self::assertSame($old->id, $this->fileIn($this->item($first), 'cover'));
        self::assertSame([], $this->audited('quire-media.file_replaced'));
    }

    public function testAFileInTooManyPlacesIsntReplaced(): void
    {
        [$old, $new] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp')];
        $item = $this->brochure('Everywhere', ['cover' => $this->valueOf($old)]);
        $this->connection()->executeStatement('INSERT INTO quire.content_object (content_id, field, object_id) SELECT ?, \'f\' || n, ? FROM generate_series(1, ?) n', [$item->id, $old->id, ContentFileWriter::MOST_PLACES]);

        try {
            $this->service(Library::class)->replace($old->id, $new->id);
            self::fail('The file was replaced.');
        } catch (FileNotReplacedException $e) {
            self::assertStringContainsString('used in 201 places, and at most 200', $e->getMessage());
        }

        self::assertSame($old->id, $this->fileIn($this->item($item), 'cover'));
    }

    public function testARefusalNamesOnlyWhatThePersonMayOpen(): void
    {
        [$old, $new] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp')];
        $this->brochure('Theirs', ['cover' => $this->valueOf($old)]);
        // Of a type the person may not edit
        $grace = $this->createUser('Grace Hopper', ['member']);
        $this->service(\Quire\Permission\Permissions::class)->grant('member', [Library::ABILITY]);
        $this->actAs($grace);
        $actions = $this->service(Actions::class);

        foreach (['quire-media.trash' => ['file' => $old->id], 'quire-media.replace' => ['file' => $old->id, 'with' => $new->id]] as $action => $arguments) {
            self::assertStringNotContainsString('Theirs', $this->assertActionRefused('1 you can\'t open', static fn () => $actions->run($action, $arguments)));
        }

        $this->actAs($this->createUser('Ada Lovelace', [Role::EDITOR]));
        $this->assertActionRefused('“Theirs”', static fn () => $actions->run('quire-media.trash', ['file' => $old->id]));
        self::assertFalse($this->libraryFile($old)->isTrashed());

        $this->actAs($this->createUser('Mel', []));
        $this->expectException(ActionDeniedException::class);
        $actions->run('quire-media.trash', ['file' => $new->id]);
    }

    public function testATakedownTakesTheFileOutOfTheLibraryWithItsSmallVersion(): void
    {
        [$photo, $other, $small] = [$this->inLibrary('photo.png'), $this->inLibrary('photo.webp'), $this->inLibrary('photo.jpg')];
        $setThumbnail = fn (LibraryFile $file, LibraryFile $thumbnail): int|string => $this->connection()->executeStatement('UPDATE quire.media_file SET thumbnail_id = ? WHERE object_id = ?', [$thumbnail->id, $file->id]);
        $setThumbnail($photo, $small);
        $setThumbnail($other, $photo);
        $item = $this->published('Consent withdrawn', ['cover' => $this->valueOf($photo), 'back' => $this->valueOf($photo)]);
        $changes = $this->service(PendingRevisionWriter::class);
        $pending = $changes->create($item->id);
        $changes->update(new UpdatePendingRevision($pending->id, $pending->version)->field('back', $this->valueOf($other)));

        $removed = $this->service(Takedown::class)->remove($photo->id, 'consent withdrawn');

        self::assertSame([$item->id], $removed['uses']->items);
        self::assertSame($small->id, $removed['thumbnail'], 'It\'s a file of the library itself, so it stays, and is named.');
        self::assertNull($this->service(LibraryFiles::class)->find($photo->id));
        self::assertNull($this->libraryFile($other)->thumbnailId, 'It was another file\'s small version.');
        self::assertNull($this->service(ObjectStore::class)->find($photo->id));
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.content_pending_revision WHERE strpos(base::text, ?) > 0 OR strpos(fields::text, ?) > 0', [$photo->id, $photo->id]), 'Nor in what changes are merged from.');
        self::assertTrue($this->service(PendingRevisionRepository::class)->merge($this->service(PendingRevisionRepository::class)->get($pending->id))->isClean());

        // One nothing else refers to goes with its file
        $thumbnail = $this->service(ObjectStore::class)->store('quire-media', (string) file_get_contents(__DIR__.'/../../packages/media/tests/Fixtures/anim.gif'));
        $this->connection()->executeStatement('UPDATE quire.media_file SET thumbnail_id = ? WHERE object_id = ?', [$thumbnail->id, $other->id]);
        self::assertNull($this->service(Takedown::class)->remove($other->id, 'copyright')['thumbnail']);
        self::assertNull($this->service(ObjectStore::class)->find($thumbnail->id));
    }

    public function testATakedownDeletesTheFileAlsoWhenAListenerFails(): void
    {
        $photo = $this->inLibrary('photo.png');
        $this->brochure('Consent withdrawn', ['cover' => $this->valueOf($photo)]);
        $object = $this->service(ObjectStore::class)->find($photo->id);
        self::assertNotNull($object);
        $files = $this->service(StorageDisks::class)->get($object->disk)->files;
        self::assertTrue($files->fileExists($object->key));
        $this->service(EventDispatcherInterface::class)->addListener(ContentUpdated::class, static fn (): never => throw new \RuntimeException('The listener failed.'));

        try {
            $this->service(Takedown::class)->remove($photo->id, 'consent withdrawn');
            self::fail('The listener\'s failure was hidden.');
        } catch (\RuntimeException $e) {
            self::assertSame('The listener failed.', $e->getMessage());
        }

        self::assertFalse($files->fileExists($object->key));
    }

    public function testTheCommandsDoWhatTheActionsDo(): void
    {
        [$old, $new] = [$this->uploaded('photo.png', 'cover'), $this->inLibrary('photo.webp')];
        $item = $this->brochure('Spring', ['cover' => $old]);
        $id = $old['id'];
        self::assertIsString($id);

        self::assertStringContainsString('is in the library', $this->console('quire:media:add', ['item' => $item->id, 'field' => 'cover']));
        self::assertStringContainsString('“Spring”', $this->console('quire:media:trash', ['file' => $id], 1));
        self::assertStringContainsString('Replaced in 1 place(s)', $this->console('quire:media:replace', ['file' => $id, 'with' => $new->id], inputs: ['yes']));
        self::assertSame($new->id, $this->fileIn($this->item($item), 'cover'));
        self::assertStringContainsString('is in the trash, and is deleted for good after 30 days', $this->console('quire:media:trash', ['file' => $id]));
        self::assertStringContainsString('is in the library', $this->console('quire:media:restore', ['file' => $id]));
        self::assertStringContainsString('is saved', $this->console('quire:media:describe', ['file' => $new->id, '--language' => 'en', '--alt' => 'A lake']));
        self::assertStringContainsString('Nothing was changed', $this->console('quire:media:describe', ['file' => $new->id, '--language' => 'en', '--alt' => ''], 1, ['no']));
        self::assertSame(['en' => 'A lake'], $this->libraryFile($new)->alt);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function published(string $title, array $fields): Content
    {
        $item = $this->brochure($title, $fields);

        return $this->service(ContentWriter::class)->transition($item->id, $item->version, Status::PUBLISH);
    }

    private function purge(LibraryFile $file, bool $collected): void
    {
        $this->service(Library::class)->trash($file->id);
        $this->connection()->executeStatement('UPDATE quire.media_file SET trashed_at = \'2020-01-01 00:00:00+00\' WHERE object_id = ?', [$file->id]);
        self::assertSame(1, $this->service(Library::class)->purgeDue());

        if ($collected) {
            $this->connection()->executeStatement('DELETE FROM quire.media_upload WHERE object_id = ?', [$file->id]);
            $this->connection()->executeStatement('DELETE FROM quire.storage_object WHERE id = ?', [$file->id]);
        }
    }

    private function firstRevision(Content $item): Revision
    {
        return array_last($this->service(RevisionRepository::class)->forContent($item->id)) ?? throw new \LogicException('No revision.');
    }

    private function item(Content $item): Content
    {
        return $this->service(ContentRepository::class)->get($item->id);
    }

    private function libraryFile(LibraryFile $file): LibraryFile
    {
        return $this->service(LibraryFiles::class)->find($file->id) ?? throw new \LogicException('Not in the library.');
    }

    private function fileIn(Content $item, string $field): ?string
    {
        $value = $item->fields[$field] ?? null;

        return \is_array($value) && \is_string($value['id'] ?? null) ? $value['id'] : null;
    }

    /**
     * The value with its keys in the order a file field writes them: the database keeps its own.
     *
     * @return array<mixed>
     */
    private function sortedLike(mixed $value): array
    {
        self::assertIsArray($value);

        return array_replace(array_intersect_key(array_flip(['id', 'name', 'type', 'size', 'width', 'height', 'alt']), $value), $value);
    }

    /**
     * The items that keep the file from being deleted.
     *
     * @return list<string>
     */
    private function usedBy(LibraryFile $file): array
    {
        try {
            $this->service(Library::class)->trash($file->id);
        } catch (FileInUseException $e) {
            return array_values(array_unique(array_map(static fn ($use): string => $use->contentId, $e->uses)));
        }

        self::fail('The file was deleted.');
    }

    private function actAs(User $user): void
    {
        $this->signIn($user);
        $this->client->request('GET', '/admin');
    }

    private function assertInvalid(string $property, string $message, \Closure $write): void
    {
        try {
            $write();
            self::fail('The write was allowed.');
        } catch (InvalidContentException $e) {
            self::assertStringContainsString($message, $e->violations[$property] ?? json_encode($e->violations, \JSON_THROW_ON_ERROR));
        }
    }

    private function assertActionRefused(string $message, \Closure $action): string
    {
        try {
            $action();
        } catch (ActionRefusedException $e) {
            self::assertStringContainsString($message, $e->getMessage());

            return $e->getMessage();
        }

        self::fail('The action was done.');
    }

    /**
     * @param list<array{string, string}> $expected Kinds and items
     */
    private function assertObstacles(array $expected, \Closure $replace): void
    {
        try {
            $replace();
            self::fail('The file was replaced.');
        } catch (FileNotReplacedException $e) {
            self::assertSame($expected, array_map(static fn (ReplaceObstacle $obstacle): array => [$obstacle->kind, $obstacle->contentId], $e->obstacles));
        }
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>         $inputs Answers
     */
    private function console(string $command, array $input, int $expected = 0, array $inputs = []): string
    {
        $tester = new CommandTester(new Application(self::$kernel ?? throw new \LogicException('No kernel.'))->find($command));
        $tester->setInputs($inputs);
        $status = $tester->execute($input);
        self::assertSame($expected, $status, $tester->getDisplay());

        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }
}
