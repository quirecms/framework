<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\LibraryFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use Quire\Content\Command\UpdatePendingRevision;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Revision\PendingRevision;
use Quire\Content\Revision\PendingRevisionRepository;
use Quire\Content\Revision\PendingRevisionWriter;
use Quire\Media\Internal\Library\ExistingImages;
use Quire\Media\Internal\Library\FreeNames;
use Quire\Media\Internal\Library\Library;
use Quire\Media\Internal\Library\LibraryFile;
use Quire\Media\Internal\Library\LibraryFiles;
use Quire\Permission\Permissions;
use Quire\Storage\ObjectStore;
use Quire\Storage\StoredObject;
use Quire\Testing\Database\QueryLog;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Quire\User\Role;
use Quire\User\User;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The library's screen and the editor's part of it, as they work without JavaScript.
 */
final class MediaLibraryScreenTest extends ExtensionTestCase
{
    use LibraryFixtures;

    private const string FIXTURES = __DIR__.'/../../packages/media/tests/Fixtures/';

    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-media', 'quire-fixture-pages', 'quire-fixture-media'];

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testTheLibraryIsForThoseWhoMayEditContentAndManagedByEditors(): void
    {
        $photo = $this->inLibrary('photo.png');
        $this->signIn('member');
        $this->client->request('GET', '/admin/media');
        self::assertContains($this->client->getResponse()->getStatusCode(), [302, 403, 404]);

        // An author may use the files, not change them
        $this->signIn($this->writer());
        $page = $this->client->request('GET', '/admin/media');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.media-panel h2', 'photo.png');
        self::assertCount(0, $page->filter('.media-describe, a[href*="ask=delete"], a[href*="show=trash"], a[href*="/replace"]'));
        $token = (string) $page->filter('.media-upload input[name=_token]')->attr('value');

        foreach ([['do' => 'trash'], ['do' => 'describe', 'name' => 'other.png']] as $change) {
            $this->client->request('POST', '/admin/media/'.$photo->id, ['_token' => $token, ...$change]);
            self::assertResponseStatusCodeSame(403);
        }

        $this->client->request('GET', '/admin/media/'.$photo->id.'/replace');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/media/add-existing', ['_token' => $token]);
        self::assertResponseStatusCodeSame(403);

        $this->signIn('editor');
        $page = $this->client->request('GET', '/admin/media');
        self::assertCount(1, $page->filter('.media-describe'));
        self::assertCount(1, $page->filter('a[href*="show=trash"]'));
    }

    public function testEveryChangeNeedsTheFormsToken(): void
    {
        $photo = $this->inLibrary('photo.png');
        $this->signIn('editor');

        foreach (['/admin/media/upload', '/admin/media/add-existing', '/admin/media/undo', '/admin/media/'.$photo->id, '/admin/media/'.$photo->id.'/replace'] as $path) {
            $this->client->request('POST', $path, ['_token' => 'forged', 'do' => 'trash', 'with' => $photo->id]);
            self::assertResponseStatusCodeSame(403, $path);
        }

        self::assertFalse($this->libraryFile($photo->id)->isTrashed());
    }

    public function testAFileIsDeliveredByTheLibraryOnlyWhenItsThere(): void
    {
        $terms = $this->inLibrary('doc.pdf', 'handout', 'terms.pdf');
        $gone = $this->inLibrary('doc.pdf', 'handout', 'gone.pdf');
        $this->service(Library::class)->trash($gone->id);
        $secret = $this->uploaded('doc.pdf', 'notes', type: 'publication', name: 'secret.pdf');
        self::assertIsString($secret['id']);
        $this->content('publication', 'Report')->fields(['notes' => $secret])->create();
        $path = static fn (string $id): string => '/admin/media/'.$id.'/file';

        $this->signIn('member');
        $this->client->request('GET', $path($terms->id));
        self::assertNotSame(200, $this->client->getResponse()->getStatusCode());

        $this->signIn($this->writer());
        $this->client->request('GET', $path($terms->id));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('terms.pdf', (string) $this->client->getResponse()->headers->get('Content-Disposition'));

        // Trashed, only on an item, and nothing at all: the same answer
        foreach ([$gone->id, $secret['id'], '01890000-0000-7000-8000-000000000000'] as $id) {
            $this->client->request('GET', $path($id));
            self::assertResponseStatusCodeSame(404);
        }

        // Whoever manages the library sees its trash, and still no item's private file
        $this->signIn('editor');
        $this->client->request('GET', $path($gone->id));
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $path($secret['id']));
        self::assertResponseStatusCodeSame(404);
    }

    public function testUsedInNamesOnlyItemsThePersonMayOpen(): void
    {
        $photo = $this->inLibrary('photo.png');
        $author = $this->writer();
        $own = $this->brochure('My own brochure', ['cover' => $this->valueOf($photo)], $author->id);
        $this->connection()->update('quire.content', ['author_id' => $author->id], ['id' => $own->id]);
        $this->brochure('Secret merger', ['cover' => $this->valueOf($photo)], $this->createUser('Grace', [Role::EDITOR])->id);

        $this->signIn($author);
        $this->client->request('GET', '/admin/media?file='.$photo->id);
        $places = $this->client->getCrawler()->filter('.media-places')->text();
        self::assertStringContainsString('My own brochure', $places);
        self::assertStringContainsString('1 item you can’t open', $places);
        self::assertStringNotContainsString('Secret merger', (string) $this->client->getResponse()->getContent());
        self::assertSelectorTextContains('.media-card', 'In use');
    }

    public function testFiltersSearchAndPages(): void
    {
        $lake = $this->inLibrary('photo.png', name: 'lake.png');
        $this->inLibrary('doc.pdf', 'handout', 'terms.pdf');
        $menu = $this->inLibrary('doc.pdf', 'handout', 'menu.pdf');
        $gone = $this->inLibrary('doc.pdf', 'handout', 'gone.pdf');
        $library = $this->service(Library::class);
        $library->describe($lake->id, null, ['en' => 'Boats at 100% speed']);
        $library->trash($gone->id);
        $menuObject = $this->service(ObjectStore::class)->find($menu->id);
        self::assertInstanceOf(StoredObject::class, $menuObject);
        $this->brochure('Spring', ['cover' => $this->valueOf($lake)]);

        $this->signIn('editor');
        $names = fn (string $query): array => $this->names($this->client->request('GET', '/admin/media'.$query));
        self::assertSame(['menu.pdf', 'terms.pdf', 'lake.png'], $this->names($this->client->request('GET', '/admin/media')));
        self::assertSame(['lake.png'], $names('?show=images'));
        self::assertSame(['menu.pdf', 'terms.pdf'], $names('?show=pdfs'));
        self::assertSame(['menu.pdf', 'terms.pdf'], $names('?show=unused'));
        self::assertSame(['gone.pdf'], $names('?show=trash'));
        self::assertSame(['lake.png'], $names('?q=boats+100%25'), 'By its alt text, a "%" being just that.');
        self::assertSame([], $names('?q=_____________'));
        self::assertSelectorTextContains('.media-empty', 'No files match');

        // A file the filter hides is never the one the panel changes
        $page = $this->client->request('GET', '/admin/media?show=pdfs&file='.$lake->id.'&ask=delete');
        self::assertSame('menu.pdf', $page->filter('.media-panel h2')->text());
        self::assertCount(0, $page->filter('.media-ask'));

        // 48 a page
        $this->connection()->executeStatement('INSERT INTO quire.storage_object (id, disk, key, size, sha256, mime_type, stored_at, created_at) SELECT gen_random_uuid(), \'quire-media.private\', \'many/\' || n, 10, md5(n::text) || md5(n::text), \'application/pdf\', now(), now() FROM generate_series(1, 60) n');
        $this->connection()->executeStatement('INSERT INTO quire.media_file (object_id, name, added_at) SELECT id, replace(key, \'many/\', \'many-\') || \'.pdf\', \'2020-01-01\' FROM quire.storage_object WHERE key LIKE \'many/%\'');
        self::assertCount(48, $this->names($this->client->request('GET', '/admin/media')));
        self::assertCount(15, $this->names($this->client->request('GET', '/admin/media?page=2')));
        self::assertCount(15, $this->names($this->client->request('GET', '/admin/media?page=99')), 'Past the end is the last page.');
    }

    public function testNotUsedCountsPastedAddresses(): void
    {
        $photo = $this->inLibrary('photo.png');
        $object = $this->service(ObjectStore::class)->find($photo->id);
        self::assertInstanceOf(StoredObject::class, $object);
        $cover = $this->uploaded('photo.webp', 'cover');
        $this->brochure('Linked', ['cover' => $cover], body: '![Lake]('.$this->service(ObjectStore::class)->url($object).')');

        $this->signIn('editor');
        self::assertSame([], $this->names($this->client->request('GET', '/admin/media?show=unused')));
        $page = $this->client->request('GET', '/admin/media');
        self::assertSame('photo.png no alt text', $page->filter('.media-card')->text(), 'The grid says nothing about what it didn\'t look for.');
        self::assertStringContainsString('Linked', $page->filter('.media-places')->text());
        // So its deletion is refused before it's tried
        $page = $this->client->request('GET', '/admin/media?file='.$photo->id.'&ask=delete');
        self::assertCount(0, $page->filter('button[value=trash]'));
    }

    public function testTheGridAsksTheDatabaseOnceForAllItsFiles(): void
    {
        $this->signIn('editor');
        $photo = $this->inLibrary('photo.png');
        $this->brochure('First', ['cover' => $this->valueOf($photo)]);
        $this->inLibrary('doc.pdf', 'handout', 'unused.pdf');
        $few = $this->queries('/admin/media?file='.$photo->id);

        foreach (range(1, 12) as $n) {
            $this->inLibrary('doc.pdf', 'handout', 'file-'.$n.'.pdf');
        }

        foreach (range(1, 5) as $n) {
            $this->brochure('More '.$n, ['cover' => $this->valueOf($photo)]);
        }

        self::assertSame($few, $this->queries('/admin/media?file='.$photo->id), 'As many queries for 14 files as for two.');
    }

    public function testFilesAreUploadedToTheLibraryItself(): void
    {
        $this->signIn($this->writer());
        $this->upload(['photo.jpg' => 'lake.jpg', 'doc.pdf' => 'terms.pdf', 'script.svg' => 'evil.svg']);
        $page = $this->client->followRedirect();
        self::assertSelectorTextContains('body', '2 files are in the library.');
        self::assertStringContainsString('“evil.svg”:', $page->filter('body')->text(), 'Which file was refused, by its name.');
        self::assertEqualsCanonicalizing(['lake.jpg', 'terms.pdf'], $this->names($page));

        $lake = $this->named('lake.jpg');
        $object = $this->service(ObjectStore::class)->find($lake->id);
        self::assertInstanceOf(StoredObject::class, $object);
        self::assertStringNotContainsString('Ohrid', (string) stream_get_contents($this->service(ObjectStore::class)->read($object)), 'The place is gone.');
        self::assertCount(2, $this->audited('quire-media.file_added'));

        // The same file again isn't a second one
        $this->upload(['photo.jpg' => 'again.jpg']);
        $page = $this->client->followRedirect();
        self::assertStringContainsString('already in the library as “lake.jpg”', $page->filter('body')->text());
        self::assertSame('lake.jpg', $page->filter('.media-panel h2')->text());

        // One in the trash stays there
        $this->service(Library::class)->trash($lake->id);
        $this->upload(['photo.jpg' => 'again.jpg']);
        self::assertStringContainsString('in the library\'s trash as “lake.jpg”', $this->client->followRedirect()->filter('body')->text());
        self::assertTrue($this->libraryFile($lake->id)->isTrashed());

        // Another file of a taken name is told apart
        $this->upload(['photo.webp' => 'terms.pdf']);
        $this->client->followRedirect();
        self::assertSame(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.media_file WHERE name LIKE \'terms (2)%\' OR name LIKE \'terms.webp\''));
    }

    public function testAnUploadLargerThanTheServerTakesIsExplained(): void
    {
        $this->signIn('editor');
        $this->client->request('POST', '/admin/media/upload', server: ['CONTENT_LENGTH' => '99999999', 'CONTENT_TYPE' => 'multipart/form-data; boundary=x']);
        self::assertResponseRedirects('/admin/media');
        self::assertStringContainsString('larger than the server accepts', $this->client->followRedirect()->filter('body')->text());
    }

    public function testAFileIsDescribedAndItsTextIsntLostByAccident(): void
    {
        $photo = $this->inLibrary('photo.png');
        $this->brochure('Spring', ['cover' => $this->valueOf($photo)]);
        $this->signIn('editor');

        $this->describe($photo, ['alt[en]' => 'A lake at dusk', 'name' => 'lake.png']);
        self::assertSame(['A lake at dusk', 'lake.png'], [$this->libraryFile($photo->id)->alt['en'] ?? null, $this->libraryFile($photo->id)->name]);

        $this->describe($photo, ['alt[en]' => '', 'name' => 'other.png']);
        $page = $this->client->followRedirect();
        self::assertStringContainsString('1 item shows this text and would have none', $page->filter('body')->text());
        self::assertSame(['A lake at dusk', 'lake.png'], [$this->libraryFile($photo->id)->alt['en'] ?? null, $this->libraryFile($photo->id)->name], 'Nothing was saved.');

        $form = $page->filter('.media-describe button')->form(['alt[en]' => '']);
        $this->tick($form, 'clear');
        $this->client->submit($form);
        self::assertArrayNotHasKey('en', $this->libraryFile($photo->id)->alt);
    }

    public function testSavingLeavesWhatOthersChangedMeanwhile(): void
    {
        $photo = $this->inLibrary('photo.png', name: 'lake.png');
        $library = $this->service(Library::class);
        $library->describe($photo->id, null, ['en' => 'A lake', 'mk' => "Езеро\nво Охрид"]);
        $this->signIn('editor');
        $form = $this->client->request('GET', '/admin/media?file='.$photo->id)->filter('.media-describe button')->form();
        self::assertTrue($form->has('alt[mk]'), 'The form has every language.');

        $library->describe($photo->id, 'ohrid.png', ['mk' => 'Охридско Езеро']);
        $form['alt[en]'] = 'A lake at dusk';
        // As browsers send it
        $form['alt[mk]'] = "Езеро\r\nво Охрид";
        $this->client->submit($form);
        self::assertResponseRedirects();
        $after = $this->libraryFile($photo->id);
        self::assertSame('ohrid.png', $after->name);
        self::assertEquals(['en' => 'A lake at dusk', 'mk' => 'Охридско Езеро'], $after->alt);

        // What the person did edit is saved over it
        $form['alt[mk]'] = 'Езеро на самрак';
        $form['name'] = 'dusk.png';
        $this->client->submit($form);
        $after = $this->libraryFile($photo->id);
        self::assertSame(['dusk.png', 'Езеро на самрак'], [$after->name, $after->alt['mk'] ?? null]);
    }

    public function testAnUnusedFileIsDeletedAndTheDeletionUndone(): void
    {
        $photo = $this->inLibrary('photo.png');
        $this->signIn('editor');
        $page = $this->client->request('GET', '/admin/media?file='.$photo->id);
        $page = $this->client->click($page->filter('a[href*="ask=delete"]')->link());
        self::assertStringContainsString('No content uses it', $page->filter('.media-ask')->text());
        $this->client->submit($page->filter('button[value=trash]')->form());
        self::assertResponseRedirects();
        self::assertTrue($this->libraryFile($photo->id)->isTrashed());

        $page = $this->client->followRedirect();
        $undo = $page->filter('form[action$="/admin/media/undo"] button')->form();
        $values = $undo->getPhpValues();

        // Someone else's deletion isn't theirs to undo there
        $this->signIn($this->createUser('Grace', [Role::EDITOR]));
        $token = $this->client->request('GET', '/admin/media')->filter('.media-upload input[name=_token]')->attr('value');
        $this->client->request('POST', '/admin/media/undo', [...$values, '_token' => $token]);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->libraryFile($photo->id)->isTrashed());

        // From the trash it's restored by anyone who manages the library
        $page = $this->client->request('GET', '/admin/media?show=trash');
        $this->client->submit($page->filter('button[value=restore]')->form());
        self::assertFalse($this->libraryFile($photo->id)->isTrashed());
    }

    public function testUndoBringsTheFileBack(): void
    {
        $photo = $this->inLibrary('photo.png');
        $this->signIn('editor');
        $page = $this->client->request('GET', '/admin/media?file='.$photo->id.'&ask=delete');
        $this->client->submit($page->filter('button[value=trash]')->form());
        $page = $this->client->followRedirect();
        $this->client->submit($page->filter('form[action$="/admin/media/undo"] button')->form());
        self::assertResponseRedirects();
        self::assertFalse($this->libraryFile($photo->id)->isTrashed());
    }

    public function testAUsedFileIsntDeletedButReplaced(): void
    {
        $old = $this->inLibrary('photo.png', name: 'old.png');
        $new = $this->inLibrary('photo.webp', name: 'new.webp');
        $pdf = $this->inLibrary('doc.pdf', 'handout', 'terms.pdf');
        $item = $this->brochure('Spring', ['cover' => $this->valueOf($old, ['alt' => 'The old lake'])]);
        $this->signIn('editor');

        $page = $this->client->request('GET', '/admin/media?file='.$old->id.'&ask=delete');
        self::assertStringContainsString('It’s in 1 item', $page->filter('.media-ask')->text());
        self::assertCount(0, $page->filter('button[value=trash]'));
        // Asked for anyway, it's refused with the reason
        $this->client->request('POST', '/admin/media/'.$old->id, ['_token' => $page->filter('.media-upload input[name=_token]')->attr('value'), 'do' => 'trash']);
        self::assertResponseRedirects();
        self::assertFalse($this->libraryFile($old->id)->isTrashed());

        $page = $this->client->click($page->filter('.media-ask a[href$="/replace"]')->link());
        self::assertSame(['new.webp'], $this->names($page), 'Files of its kind, without itself.');
        $page = $this->client->click($page->filter('a.media-card')->link());
        $says = $page->filter('.media-replace')->text();
        self::assertStringNotContainsString('Not used', $says, 'What it would do is said once.');
        self::assertStringContainsString('1 item switches to it', $says);
        self::assertStringContainsString('has no alt text in the language of 1 item', $says);
        $this->client->submit($page->filter('.media-replace button[type=submit]')->form());
        self::assertResponseRedirects();
        self::assertSame($new->id, $this->idIn($this->fresh($item)->fields, 'cover'));
        self::assertStringContainsString('1 item now uses “new.webp”', $this->client->followRedirect()->filter('body')->text());

        // A PDF in an image's place is refused, and nothing changes
        $token = $this->client->request('GET', '/admin/media/'.$new->id.'/replace?with='.$old->id)->filter('.media-replace input[name=_token]')->attr('value');
        $this->client->request('POST', '/admin/media/'.$new->id.'/replace', ['_token' => $token, 'with' => $pdf->id]);
        self::assertResponseRedirects();
        self::assertSame($new->id, $this->idIn($this->fresh($item)->fields, 'cover'));
    }

    public function testImagesOfItemsAreAddedAtOnce(): void
    {
        $this->brochure('Spring', ['cover' => $this->uploaded('photo.png', 'cover'), 'sketch' => $this->uploaded('photo.webp', 'sketch'), 'handout' => $this->uploaded('doc.pdf', 'handout', name: 'terms.pdf')]);
        $this->content('publication', 'Report')->fields(['cover' => $this->uploaded('photo.jpg', 'cover', type: 'publication'), 'notes' => $this->uploaded('anim.gif', 'notes', type: 'publication')])->create();

        $this->signIn($this->writer());
        self::assertCount(0, $this->client->request('GET', '/admin/media')->filter('.media-existing'));

        $this->signIn('editor');
        $page = $this->client->request('GET', '/admin/media');
        self::assertStringContainsString('2 images are only on their own items', $page->filter('.media-existing')->text());
        self::assertStringContainsString('all other editors see them', $page->filter('.media-existing')->text());
        $this->client->submit($page->filter('.media-existing button')->form());
        $page = $this->client->followRedirect();
        self::assertEqualsCanonicalizing(['photo.png', 'photo.jpg'], $this->names($page), 'Neither a closed field\'s image nor a PDF.');
        self::assertCount(0, $page->filter('.media-existing'));
        self::assertCount(1, $this->audited('quire-media.files_added'));
    }

    public function testOnlyImagesOfItemsThePersonMayEditAreAddedAtOnce(): void
    {
        $shared = $this->uploaded('photo.png', 'cover');
        $this->content('publication', 'Secret merger')->fields(['cover' => $this->uploaded('photo.jpg', 'cover', type: 'publication', name: 'merger.jpg')])->create();
        $this->content('publication', 'Another secret')->fields(['cover' => $shared])->create();
        $this->service(Permissions::class)->grant(Role::MEMBER, ['quire.admin.access', 'content.brochure.edit_any', Library::ABILITY]);
        $this->signIn('member');
        self::assertCount(0, $this->client->request('GET', '/admin/media')->filter('.media-existing'));
        $token = $this->client->getCrawler()->filter('.media-upload input[name=_token]')->attr('value');
        $this->client->request('POST', '/admin/media/add-existing', ['_token' => $token]);
        self::assertResponseRedirects();
        self::assertSame([], $this->libraryNames());

        // The same image is on an item of theirs too, whichever comes first
        $this->brochure('Spring', ['cover' => $shared]);
        $page = $this->client->request('GET', '/admin/media');
        self::assertStringContainsString('1 image is only on its own item', $page->filter('.media-existing')->text());
        $this->client->submit($page->filter('.media-existing button')->form());
        self::assertSame(['photo.png'], $this->libraryNames());

        // The console, for whoever runs the site, adds all
        self::assertSame(1, $this->service(ExistingImages::class)->add(null, forPerson: false)->added);
        self::assertSame(['merger.jpg', 'photo.png'], $this->libraryNames());
    }

    public function testAFailureAfterTheSaveDoesntStopThePublishing(): void
    {
        $this->connection()->executeStatement('CREATE FUNCTION quire.fail_for_test() RETURNS trigger LANGUAGE plpgsql AS \'BEGIN RAISE EXCEPTION \'\'no\'\'; END\'');
        $this->connection()->executeStatement('CREATE TRIGGER fail_for_test BEFORE INSERT ON quire.media_file FOR EACH ROW EXECUTE FUNCTION quire.fail_for_test()');
        $this->signIn('editor');
        $form = $this->client->request('GET', '/admin/content/brochure/new')->filter('button[name=intent][value="transition:publish"]')->form();
        $this->attach($form, 'cover', 'photo.png', 'lake.png');
        $item = $this->submit($form, 'Spring');

        self::assertSame('published', $item->status);
        self::assertStringContainsString('It\'s saved, but not everything', $this->client->followRedirect()->filter('body')->text());
        self::assertSame([], $this->libraryNames());
    }

    public function testOnlyTheFilterThatNeedsItReadsAllContentForEveryFile(): void
    {
        $this->inLibrary('photo.png');
        $this->inLibrary('photo.webp');
        $this->signIn('editor');
        $scans = function (string $path): array {
            $log = $this->service(QueryLog::class);
            $log->start();
            $this->client->request('GET', $path);
            $queries = $log->stop();
            self::assertResponseIsSuccessful();

            return [\count(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'regexp_matches'))), \count(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'strpos(c.body')))];
        };

        self::assertSame([0, 1], $scans('/admin/media'), 'One look for the chosen file\'s address.');
        self::assertSame([1, 1], $scans('/admin/media?show=unused'));
        self::assertSame([0, 0], $scans('/admin/media/'.$this->named('photo.png')->id.'/replace'));
        self::assertSame([0, 0], $scans('/admin/content/brochure/new'));
    }

    public function testTakenNamesAreReadOnceHoweverMany(): void
    {
        $this->connection()->executeStatement('INSERT INTO quire.storage_object (id, disk, key, size, sha256, mime_type, stored_at, created_at) SELECT gen_random_uuid(), \'quire-media.public\', \'many/\' || n, 10, md5(n::text) || md5(n::text), \'image/jpeg\', now(), now() FROM generate_series(1, 1200) n');
        $this->connection()->executeStatement('INSERT INTO quire.media_file (object_id, name, width, height, added_at) SELECT id, CASE key WHEN \'many/1\' THEN \'Image.jpg\' ELSE replace(key, \'many/\', \'image (\') || \').jpg\' END, 1, 1, now() FROM quire.storage_object WHERE key LIKE \'many/%\'');
        $names = new FreeNames($this->connection());
        self::assertSame(['image (1201).jpg', 'image (1202).jpg', 'IMAGE (1203).jpg'], $this->assertQueryCount(1, static fn (): array => [$names->of('image.jpg'), $names->of('image.jpg'), $names->of('IMAGE.jpg')]));

        // What's in a name is never a pattern, and one it made is taken for one that's sent so
        self::assertSame(['im%ge.jpg', 'im%ge (2).jpg', 'im%ge (2) (2).jpg', 'no extension', 'no extension (2)'], [$names->of('im%ge.jpg'), $names->of('im%ge.jpg'), $names->of('im%ge (2).jpg'), $names->of('no extension'), $names->of('no extension')]);
        $long = str_repeat('ж', 196).'.jpg';
        self::assertSame($long, $names->of($long));
        self::assertLessThanOrEqual(200, mb_strlen($names->of($long)));
        self::assertStringEndsWith(' (3).jpg', $names->of($long));
    }

    public function testFilesPastTheLimitOfOneUploadAreSaid(): void
    {
        $this->signIn('editor');
        $page = $this->client->request('GET', '/admin/media');
        self::assertStringContainsString('20 at a time', $page->filter('#media-files-help')->text());
        $files = [];

        foreach (range(1, 21) as $n) {
            $path = $this->copyOf('doc.pdf', $n.'.pdf');
            file_put_contents($path, "\n% ".$n."\n", \FILE_APPEND);
            $files[] = new UploadedFile($path, $n.'.pdf', null, null, true);
        }

        $this->client->request('POST', '/admin/media/upload', ['_token' => $page->filter('.media-upload input[name=_token]')->attr('value')], ['files' => $files]);
        $says = $this->client->followRedirect()->filter('body')->text();
        self::assertStringContainsString('20 files are taken at a time', $says);
        self::assertStringContainsString('20 files are in the library', $says);
    }

    public function testAnUploadInTheEditorIsKeptInTheLibraryWhenTheBoxSaysSo(): void
    {
        $this->signIn('editor');
        $form = $this->editor();
        self::assertTrue($this->checked($form, 'cover', 'library'), 'An image is, unless the box is cleared.');
        self::assertFalse($this->checked($form, 'handout', 'library'), 'A PDF only when it\'s ticked.');
        self::assertFalse($form->has('fields[sketch][library]'), 'A field that gives nothing to the library doesn\'t ask.');

        $this->attach($form, 'cover', 'photo.png', 'lake.png');
        $this->attach($form, 'handout', 'doc.pdf', 'terms.pdf');
        $this->attach($form, 'sketch', 'photo.webp', 'sketch.webp');
        $item = $this->submit($form, 'Spring');
        self::assertSame(['lake.png'], $this->libraryNames());
        self::assertStringContainsString('“lake.png” is in the library too', $this->client->followRedirect()->filter('body')->text());

        // Later, for the file the item already has
        $form = $this->editor($item);
        $this->tick($form, 'fields[handout][library_current]');
        $this->submit($form, 'Spring', $item);
        self::assertSame(['lake.png', 'terms.pdf'], $this->libraryNames());
    }

    public function testAnUploadStaysTheItemsWhenTheBoxIsCleared(): void
    {
        $this->signIn('editor');
        $form = $this->editor();
        $this->untick($form, 'fields[cover][library]');
        $this->attach($form, 'cover', 'photo.png', 'lake.png');
        $this->submit($form, 'Spring');
        self::assertSame([], $this->libraryNames());
    }

    public function testTheBoxStaysAsItWasLeftWhenASaveIsRefused(): void
    {
        $this->signIn('editor');

        foreach ([false, true] as $keep) {
            $form = $this->editor();

            if (!$keep) {
                $this->untick($form, 'fields[cover][library]');
            }

            // Refused: there's no title. The upload is kept, and shown as the item's file
            $form['title'] = '';
            $this->attach($form, 'cover', 'photo.png', 'lake.png');
            $this->client->submit($form);
            self::assertResponseIsUnprocessable();
            $form = $this->client->getCrawler()->filter('button[name=intent][value="save"]')->form();
            self::assertSame($keep, $this->checked($form, 'cover', 'library'));
            self::assertSame($keep, $this->checked($form, 'cover', 'library_current'));
            $this->submit($form, 'Spring');
            self::assertSame($keep ? ['lake.png'] : [], $this->libraryNames());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusals(): iterable
    {
        yield 'an unknown name' => ['named'];
        yield 'an upload that isn\'t an image' => ['upload'];
        yield 'a file that was deleted meanwhile' => ['choose'];
    }

    #[DataProvider('refusals')]
    public function testARefusedFileLeavesTheFieldAsItWas(string $how): void
    {
        foreach (range(1, 25) as $n) {
            $this->connection()->executeStatement('INSERT INTO quire.storage_object (id, disk, key, size, sha256, mime_type, stored_at, created_at) VALUES (gen_random_uuid(), \'quire-media.public\', ?, 10, ?, \'image/png\', now(), now())', ['many/'.$n, hash('sha256', (string) $n)]);
        }

        $this->connection()->executeStatement('INSERT INTO quire.media_file (object_id, name, width, height, added_at) SELECT id, key, 1, 1, \'2020-01-01\' FROM quire.storage_object WHERE key LIKE \'many/%\'');
        $other = $this->inLibrary('photo.webp');
        $item = $this->brochure('Spring', ['cover' => $cover = $this->uploaded('photo.png', 'cover'), 'back' => [...$this->uploaded('photo.jpg', 'back'), 'alt' => 'The back']]);
        self::assertIsString($cover['id']);
        $this->signIn('editor');
        $form = $this->editor($item);
        $form['fields[cover][alt]'] = 'A lake at dusk';

        if ('named' === $how) {
            $form['fields[cover][named]'] = 'nope.jpg';
        } elseif ('upload' === $how) {
            $this->attach($form, 'cover', 'script.svg', 'notes.txt');
        } else {
            $form['fields[cover][choose]'] = $other->id;
            $this->service(Library::class)->trash($other->id);
        }

        $this->client->submit($form);
        self::assertResponseIsUnprocessable();
        $page = $this->client->getCrawler();
        self::assertStringContainsString('photo.png', $page->filter('.media-field__current')->first()->text());
        $form = $page->filter('button[name=intent][value="save"]')->form();
        $sent = $form->getValues();
        self::assertSame([$cover['id'], 'A lake at dusk', 'named' === $how ? 'nope.jpg' : ''], [$sent['fields[cover][id]'], $sent['fields[cover][alt]'], $sent['fields[cover][named]']]);
        self::assertFalse($this->checked($form, 'cover', 'library_current'), 'The file it had isn\'t shared because another was refused.');

        // Saved again without the refused file, nothing else changed: the cover is there, with its text
        $form['fields[cover][named]'] = '';
        $item = $this->submit($form, 'Spring', $item);
        self::assertIsArray($item->fields['cover']);
        self::assertSame([$cover['id'], 'A lake at dusk'], [$item->fields['cover']['id'], $item->fields['cover']['alt'] ?? null]);
        self::assertIsArray($item->fields['back']);
        self::assertSame('The back', $item->fields['back']['alt'] ?? null);
    }

    public function testARefusedFormShowsNoFileThePersonMayNotSee(): void
    {
        $private = $this->uploaded('photo.webp', 'cover');
        self::assertIsString($private['id']);
        $this->inLibrary('photo.png');
        $this->signIn('editor');
        $form = $this->editor();
        $values = $form->getPhpValues();
        self::assertIsArray($values['fields']);
        self::assertIsArray($values['fields']['cover']);
        $values['fields']['cover'] = [...$values['fields']['cover'], 'id' => $private['id'], 'name' => 'mine.webp', 'named' => 'nope.jpg'];
        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseIsUnprocessable();
        self::assertCount(0, $this->client->getCrawler()->filter('.media-field__current'));
        self::assertStringNotContainsString($private['id'], (string) $this->client->getResponse()->getContent());
    }

    public function testAForgedBoxOfAClosedFieldAddsNothing(): void
    {
        $this->signIn('editor');
        $form = $this->editor();
        $this->attach($form, 'cover', 'photo.png', 'lake.png');
        $this->untick($form, 'fields[cover][library]');
        $this->attach($form, 'sketch', 'photo.webp', 'sketch.webp');
        $values = $form->getPhpValues();
        self::assertIsArray($values['fields']);
        self::assertIsArray($values['fields']['sketch']);
        $values['fields']['sketch']['library'] = '1';
        $values['fields']['sketch']['library_current'] = '1';
        $values['title'] = 'Spring';
        $this->client->request('POST', $form->getUri(), $values, $form->getPhpFiles());
        self::assertResponseRedirects();
        self::assertSame([], $this->libraryNames());
    }

    public function testAnUploadInUnpublishedChangesEntersFromThem(): void
    {
        $item = $this->brochure('Spring', ['cover' => $this->uploaded('photo.png', 'cover')]);
        $this->connection()->executeStatement('UPDATE quire.content SET status = \'published\', published_at = \'2020-01-01 00:00:00+00\' WHERE id = ?', [$item->id]);
        $editor = $this->signIn('editor');
        $changes = $this->service(PendingRevisionWriter::class);
        $pending = $changes->create($item->id, $editor->id);
        $changes->update(new UpdatePendingRevision($pending->id, $pending->version)->title('Spring, changed'));

        $form = $this->editor($item);
        $this->attach($form, 'back', 'photo.webp', 'back.webp');
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertSame(['back.webp'], $this->libraryNames());
        self::assertArrayNotHasKey('back', array_filter($this->fresh($item)->fields, static fn (mixed $value): bool => null !== $value), 'The item itself didn\'t change.');
        $pending = $this->service(PendingRevisionRepository::class)->find($pending->id);
        self::assertInstanceOf(PendingRevision::class, $pending);
        self::assertSame($this->named('back.webp')->id, $this->idIn($pending->proposed->fields, 'back'));
    }

    public function testAFileIsChosenFromTheLibraryInTheEditor(): void
    {
        $photo = $this->inLibrary('photo.png', name: 'lake.png');
        $pdf = $this->inLibrary('doc.pdf', 'handout', 'terms.pdf');
        $this->signIn('editor');

        $form = $this->editor();
        $page = $this->client->getCrawler();
        self::assertSame(['', $photo->id], $page->filter('input[name="fields[cover][choose]"]')->extract(['value']), 'Only what the field takes.');

        $form['fields[cover][choose]'] = $photo->id;
        $item = $this->submit($form, 'Spring');
        self::assertSame($photo->id, $this->idIn($item->fields, 'cover'));
        self::assertIsArray($item->fields['cover']);
        self::assertArrayNotHasKey('alt', $item->fields['cover'], 'So the library\'s text is shown.');

        // A field that isn't for everyone offers none
        $publication = $this->client->request('GET', '/admin/content/publication/new');
        self::assertCount(2, $publication->filter('input[name="fields[cover][choose]"]'));
        self::assertCount(0, $publication->filter('input[name="fields[notes][choose]"], input[name="fields[pdf][choose]"]'));

        // A PDF put into the image's field by hand
        $form = $this->editor($item);
        $values = $form->getPhpValues();
        self::assertIsArray($values['fields']);
        self::assertIsArray($values['fields']['cover']);
        $values['fields']['cover']['choose'] = $pdf->id;
        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseIsUnprocessable();
        self::assertSame($photo->id, $this->idIn($this->fresh($item)->fields, 'cover'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notInTheLibrary(): iterable
    {
        yield 'in the trash' => ['trashed'];
        yield 'someone\'s private file' => ['private'];
        yield 'no ID' => ['nonsense'];
    }

    #[DataProvider('notInTheLibrary')]
    public function testWhatIsntInTheLibraryCantBeChosen(string $which): void
    {
        $trashed = $this->inLibrary('photo.png');
        $this->service(Library::class)->trash($trashed->id);
        $private = $this->uploaded('photo.webp', 'notes', type: 'publication')['id'];
        self::assertIsString($private);
        $item = $this->brochure('Spring', ['cover' => $this->uploaded('photo.jpg', 'cover')]);
        $this->signIn('editor');
        $form = $this->editor($item);
        $values = $form->getPhpValues();
        self::assertIsArray($values['fields']);
        self::assertIsArray($values['fields']['back']);
        $values['fields']['back']['choose'] = ['trashed' => $trashed->id, 'private' => $private, 'nonsense' => 'x'][$which];
        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseIsUnprocessable();
        self::assertNull($this->idIn($this->fresh($item)->fields, 'back'));
    }

    public function testAnOlderFileIsChosenByItsName(): void
    {
        $photo = $this->inLibrary('photo.png', name: 'lake.png');
        $this->connection()->executeStatement('INSERT INTO quire.storage_object (id, disk, key, size, sha256, mime_type, stored_at, created_at) SELECT gen_random_uuid(), \'quire-media.public\', \'many/\' || n, 10, md5(n::text) || md5(n::text), \'image/png\', now(), now() FROM generate_series(1, 26) n');
        $this->connection()->executeStatement('INSERT INTO quire.media_file (object_id, name, width, height, added_at) SELECT id, \'twin.png\', 1, 1, now() + interval \'1 day\' FROM quire.storage_object WHERE key LIKE \'many/%\'');
        $this->signIn('editor');

        $form = $this->editor();
        self::assertNotContains($photo->id, $this->client->getCrawler()->filter('input[name="fields[cover][choose]"]')->extract(['value']));
        $form['fields[cover][named]'] = 'LAKE.png';
        $item = $this->submit($form, 'Spring');
        self::assertSame($photo->id, $this->idIn($item->fields, 'cover'));

        foreach (['twin.png' => 'Several files', 'none.png' => 'No file in the library'] as $name => $says) {
            $form = $this->editor($item);
            $form['fields[back][named]'] = $name;
            $this->client->submit($form);
            self::assertResponseIsUnprocessable();
            self::assertStringContainsString($says, $this->client->getCrawler()->filter('body')->text());
        }
    }

    public function testTheAuditLogDescribesWhatTheLibraryDid(): void
    {
        $this->signIn('admin');
        $photo = $this->inLibrary('photo.png');
        $page = $this->client->request('GET', '/admin/media?file='.$photo->id.'&ask=delete');
        $this->client->submit($page->filter('button[value=trash]')->form());
        self::assertStringContainsString('Moved “photo.png” to the media library’s trash', $this->client->request('GET', '/admin/activity')->filter('body')->text());
    }

    /**
     * @param array<string, string> $files Fixtures, and the names they're sent under
     */
    private function upload(array $files): void
    {
        $token = $this->client->request('GET', '/admin/media')->filter('.media-upload input[name=_token]')->attr('value');
        $sent = [];

        foreach ($files as $fixture => $name) {
            $sent[] = new UploadedFile($this->copyOf($fixture, $name), $name, null, null, true);
        }

        $this->client->request('POST', '/admin/media/upload', ['_token' => $token], ['files' => $sent]);
        self::assertResponseRedirects();
    }

    /**
     * @param array<string, string> $values
     */
    private function describe(LibraryFile $file, array $values): void
    {
        $page = $this->client->request('GET', '/admin/media?file='.$file->id);
        $this->client->submit($page->filter('.media-describe button')->form($values));
        self::assertResponseRedirects();
    }

    private function editor(?Content $item = null): Form
    {
        $page = $this->client->request('GET', '/admin/content/brochure/'.($item->id ?? 'new'));
        self::assertResponseIsSuccessful();

        return $page->filter('button[name=intent][value="save"]')->form();
    }

    private function submit(Form $form, string $title, ?Content $item = null): Content
    {
        $form['title'] = $title;
        $this->client->submit($form);
        self::assertResponseRedirects(message: $this->client->getCrawler()->filter('body')->text(''));
        $id = $item->id ?? $this->connection()->fetchOne('SELECT id FROM quire.content WHERE type = \'brochure\' ORDER BY id DESC LIMIT 1');
        self::assertIsString($id);

        return $this->service(ContentRepository::class)->get($id);
    }

    private function attach(Form $form, string $field, string $fixture, string $name): void
    {
        $input = $form['fields['.$field.'][file]'];
        self::assertInstanceOf(FileFormField::class, $input);
        $input->upload($this->copyOf($fixture, $name));
    }

    private function copyOf(string $fixture, string $name): string
    {
        $directory = sys_get_temp_dir().'/quire-library-screen-'.bin2hex(random_bytes(4));
        mkdir($directory);
        copy(self::FIXTURES.$fixture, $directory.'/'.$name);

        return $directory.'/'.$name;
    }

    private function checked(Form $form, string $field, string $box): bool
    {
        return \array_key_exists('fields['.$field.']['.$box.']', $form->getValues());
    }

    private function tick(Form $form, string $name): void
    {
        $box = $form[$name];
        self::assertInstanceOf(ChoiceFormField::class, $box);
        $box->tick();
    }

    private function untick(Form $form, string $name): void
    {
        $box = $form[$name];
        self::assertInstanceOf(ChoiceFormField::class, $box);
        $box->untick();
    }

    /**
     * Someone who writes items of their own and doesn't manage the library: a member who may.
     */
    private function writer(): User
    {
        $this->service(Permissions::class)->grant(Role::MEMBER, ['quire.admin.access', 'content.brochure.edit_own']);

        return $this->createUser('Ada', [Role::MEMBER], username: 'ada');
    }

    private function queries(string $path): int
    {
        // Once to warm what's cached between requests
        $this->client->request('GET', $path);
        $log = $this->service(QueryLog::class);
        $log->start();
        $this->client->request('GET', $path);
        $queries = $log->stop();
        self::assertResponseIsSuccessful();
        self::assertNotSame([], $queries);

        return \count($queries);
    }

    /**
     * @return list<string>
     */
    private function names(Crawler $page): array
    {
        return $page->filter('.media-grid .media-card__name')->each(static fn (Crawler $card): string => trim($card->text()));
    }

    /**
     * @return list<string>
     */
    private function libraryNames(): array
    {
        /** @var list<string> $names */
        $names = $this->connection()->fetchFirstColumn('SELECT name FROM quire.media_file ORDER BY name');

        return $names;
    }

    private function named(string $name): LibraryFile
    {
        $id = $this->connection()->fetchOne('SELECT object_id FROM quire.media_file WHERE name = ?', [$name]);
        self::assertIsString($id);

        return $this->libraryFile($id);
    }

    private function libraryFile(string $id): LibraryFile
    {
        return $this->service(LibraryFiles::class)->find($id) ?? self::fail('Not in the library.');
    }

    private function fresh(Content $item): Content
    {
        return $this->service(ContentRepository::class)->get($item->id);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function idIn(array $fields, string $name): ?string
    {
        $value = $fields[$name] ?? null;
        $id = \is_array($value) ? $value['id'] ?? null : null;

        return \is_string($id) ? $id : null;
    }
}
