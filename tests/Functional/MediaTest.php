<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\ContentTypesParameter;
use Quire\Content\Check\CheckResult;
use Quire\Content\Check\ContentChecker;
use Quire\Content\Command\CreateContent;
use Quire\Content\Command\UpdateContent;
use Quire\Content\Command\UpdatePendingRevision;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\ContentWriter;
use Quire\Content\Event\ContentUpdated;
use Quire\Content\Exception\InvalidContentException;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Revision\PendingRevisionRepository;
use Quire\Content\Revision\PendingRevisionWriter;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Media\FileField;
use Quire\Media\Internal\Takedown;
use Quire\Media\Internal\Twig\MediaRuntime;
use Quire\Media\Internal\Uploads;
use Quire\Storage\ObjectStore;
use Quire\Storage\StoredObject;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * File fields (quire/media): uploaded in the editor without JavaScript, cleaned of metadata, stored by
 * who may see them, and delivered only to those who may.
 */
final class MediaTest extends ExtensionTestCase
{
    use ClockSensitiveTrait;

    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-media', 'quire-fixture-pages', 'quire-fixture-media'];

    private const string FIXTURES = __DIR__.'/../../packages/media/tests/Fixtures/';

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testAnImageUploadedInTheEditorIsPublicAndWithoutItsMetadata(): void
    {
        $this->signIn();
        $item = $this->save(null, ['title' => 'Cover story', 'fields[cover][alt]' => 'A lake at dusk'], ['cover' => 'photo.jpg']);

        $cover = $item->fields['cover'] ?? null;
        self::assertIsArray($cover);
        self::assertSame(['photo.jpg', 'image/jpeg', 'A lake at dusk'], [$cover['name'], $cover['type'], $cover['alt']]);
        self::assertIsInt($cover['width']);

        $object = $this->object($cover);
        self::assertSame(FileField::PUBLIC_DISK, $object->disk);
        $bytes = (string) stream_get_contents($this->service(ObjectStore::class)->read($object));
        self::assertStringNotContainsString('SN123456789', $bytes, 'The camera\'s serial number is gone.');
        self::assertStringNotContainsString('Ohrid', $bytes, 'The place is gone.');
    }

    public function testAnImageWithoutAltTextIsReportedUnlessDecorative(): void
    {
        $this->signIn();
        $checker = $this->service(ContentChecker::class);
        $found = static fn (Content $item): array => array_map(static fn (CheckResult $result): ?string => $result->finding->property, array_filter($checker->check($item)->results, static fn (CheckResult $result): bool => 'quire-media.alt-text' === $result->check));

        $undescribed = $this->save(null, ['title' => 'Undescribed'], ['cover' => 'photo.png']);
        self::assertSame(['fields.cover'], array_values($found($undescribed)));

        $decorative = $this->save(null, ['title' => 'Decorative', 'fields[cover][decorative]' => '1'], ['cover' => 'photo.png']);
        self::assertSame('', \is_array($decorative->fields['cover'] ?? null) ? $decorative->fields['cover']['alt'] ?? null : null);
        self::assertSame([], $found($decorative));
    }

    public function testAPdfIsDeliveredToVisitorsOnlyWhenTheItemIsPublic(): void
    {
        $this->signIn();
        $item = $this->save(null, ['title' => 'Annual report'], ['pdf' => 'doc.pdf']);
        $pdf = $item->fields['pdf'] ?? null;
        self::assertIsArray($pdf);
        self::assertSame(FileField::PRIVATE_DISK, $this->object($pdf)->disk, 'Every file that isn\'t an image goes through Quire.');
        $url = '/_quire/files/'.$item->id.'/pdf/doc.pdf';

        $this->signOut();
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(404, 'A draft\'s file is not for visitors.');

        $this->connection()->executeStatement('UPDATE quire.content SET status = \'published\', published_at = \'2020-01-01 00:00:00+00\' WHERE id = ?', [$item->id]);
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringStartsWith('attachment;', (string) $this->client->getResponse()->headers->get('Content-Disposition'), 'Downloaded, never opened as a page of the site.');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertStringContainsString('sandbox', (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');

        $this->client->request('GET', '/_quire/files/'.$item->id.'/cover/doc.pdf');
        self::assertResponseStatusCodeSame(404, 'A field without a file has nothing to deliver.');
    }

    /**
     * A withheld file ("Ask for an email before the PDF") isn't served to visitors by the file route, as
     * data on the field, with nothing listening: with no extension delivering it (none here), it's
     * unavailable, never open. Editors still get it; turned off, it's served again.
     */
    public function testAWithheldFileIsntServedToVisitors(): void
    {
        $object = $this->service(ObjectStore::class)->store(FileField::PRIVATE_DISK, (string) file_get_contents(self::FIXTURES.'doc.pdf'));
        $item = $this->content('publication', 'Gated report')
            ->fields(['pdf' => ['id' => $object->id, 'name' => 'report.pdf', 'type' => 'application/pdf', 'size' => $object->size], 'gated' => true])
            ->published(new \DateTimeImmutable('2020-01-01'))
            ->create();
        $url = '/_quire/files/'.$item->id.'/pdf/report.pdf';

        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(404, 'Withheld from visitors.');

        $this->signIn();
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful('Not from those who may edit it.');

        $this->signOut();
        $this->connection()->executeStatement('UPDATE quire.content SET fields = jsonb_set(fields, \'{gated}\', \'false\') WHERE id = ?', [$item->id]);
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful('Turned off, it\'s served again.');
    }

    /**
     * A file is delivered as its page is: an extension's visibility rule that hides the page from guests
     * hides its files too.
     */
    public function testAnExtensionsVisibilityRuleHidesTheFileToo(): void
    {
        $object = $this->service(ObjectStore::class)->store(FileField::PRIVATE_DISK, (string) file_get_contents(self::FIXTURES.'doc.pdf'));
        $notice = $this->content('notice', 'Members meeting')
            ->fields(['audience' => 'members', 'leaflet' => ['id' => $object->id, 'name' => 'agenda.pdf', 'type' => 'application/pdf', 'size' => $object->size]])
            ->published(new \DateTimeImmutable('2020-01-01'))
            ->create();
        $url = '/_quire/files/'.$notice->id.'/leaflet/agenda.pdf';

        $this->client->request('GET', '/notices/members-meeting');
        self::assertResponseStatusCodeSame(404, 'The page is hidden from guests.');
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(404, 'So is its file.');

        $this->signIn('member');
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful('A member gets it.');
    }

    public function testAPrivateFieldIsOnlyForThoseWhoMayEditTheItem(): void
    {
        $this->signIn();
        $item = $this->save(null, ['title' => 'With notes'], ['notes' => 'photo.png']);
        $this->connection()->executeStatement('UPDATE quire.content SET status = \'published\', published_at = \'2020-01-01 00:00:00+00\' WHERE id = ?', [$item->id]);
        $notes = $item->fields['notes'] ?? null;
        self::assertIsArray($notes);
        self::assertSame(FileField::PRIVATE_DISK, $this->object($notes)->disk, 'A private field\'s images aren\'t public either.');
        $url = '/_quire/files/'.$item->id.'/notes/photo.png';

        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        $this->signOut();
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(404);
    }

    public function testWhatIsntAnAcceptedKindIsRefusedAtItsField(): void
    {
        $this->signIn();
        $crawler = $this->client->request('GET', '/admin/content/publication/new');
        $form = $this->form($crawler->filter('button[name=intent][value="save"]')->form(['title' => 'Disguised']));
        $copy = $this->copy('page.html', 'report.pdf');
        $this->file($form, 'pdf')->upload($copy);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#field-pdf-error', 'Only PDFs can be uploaded here.');
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.content WHERE title = \'Disguised\''));
    }

    public function testAFileLargerThanTheFieldAllowsIsRefused(): void
    {
        $this->signIn();
        $crawler = $this->client->request('GET', '/admin/content/publication/new');
        $form = $this->form($crawler->filter('button[name=intent][value="save"]')->form(['title' => 'Too big']));
        $big = $this->copy('doc.pdf', 'big.pdf');
        file_put_contents($big, str_repeat("% padding\n", 120_000), \FILE_APPEND);
        $this->file($form, 'pdf')->upload($big);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#field-pdf-error', 'larger than 1 MB');
    }

    /**
     * An ID copied from another item's form must not attach that item's file: the form names files by
     * ID, so the ID alone must not be enough.
     */
    public function testAnotherItemsFileCantBeAttachedByItsId(): void
    {
        $this->signIn();
        $secret = $this->save(null, ['title' => 'Members only'], ['notes' => 'doc.pdf']);
        $notes = $secret->fields['notes'] ?? null;
        self::assertIsArray($notes);

        $this->signIn('editor');
        $crawler = $this->client->request('GET', '/admin/content/publication/new');
        $form = $crawler->filter('button[name=intent][value="save"]')->form(['title' => 'Stealing']);
        $this->client->request('POST', $form->getUri(), [...$form->getPhpValues(), 'fields' => ['notes' => ['id' => $notes['id'], 'name' => 'mine.pdf']]]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#field-notes-error', 'Choose the file again');
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.content WHERE title = \'Stealing\''));
    }

    public function testEveryWriteOnSomeonesBehalfChecksTheFilesItNames(): void
    {
        $this->signIn();
        $secret = $this->save(null, ['title' => 'Members only'], ['notes' => 'doc.pdf']);
        $notes = $secret->fields['notes'] ?? null;
        self::assertIsArray($notes);
        $editor = $this->createUser('Grace Hopper', ['editor']);
        $writer = $this->service(ContentWriter::class);
        $other = $writer->create(new CreateContent('publication', 'Other'));

        $this->assertRefused(static fn () => $writer->update(new UpdateContent($other->id, $other->version, actorId: $editor->id)->field('notes', $notes)));
        $this->assertRefused(static fn () => $writer->create(new CreateContent('publication', 'New', fields: ['notes' => $notes], actorId: $editor->id)));

        // A change waiting for review is its author's
        $changes = $this->service(PendingRevisionWriter::class);
        $pending = $changes->create($other->id, $editor->id);
        $this->assertRefused(static fn () => $changes->update(new UpdatePendingRevision($pending->id, $pending->version)->field('notes', $notes)));

        // The operator's writes (console, PHP) name no one and aren't checked
        $other = $writer->update(new UpdateContent($other->id, $other->version)->field('notes', $notes));
        self::assertSame($notes['id'], \is_array($other->fields['notes'] ?? null) ? $other->fields['notes']['id'] : null);
    }

    public function testAChangesOwnUploadStillPublishesAfterTheGracePeriod(): void
    {
        $editor = $this->createUser('Grace Hopper', ['editor']);
        $writer = $this->service(ContentWriter::class);
        $item = $writer->create(new CreateContent('publication', 'Reviewed'));
        $changes = $this->service(PendingRevisionWriter::class);
        $pending = $changes->create($item->id, $editor->id);
        $upload = $this->upload('notes', $editor->id);
        $changes->update(new UpdatePendingRevision($pending->id, $pending->version)->field('notes', $upload));

        // Approved days later: the upload is no longer recent, but the change holds it
        $this->connection()->executeStatement('DELETE FROM quire.media_upload');
        $item = $writer->publishPendingRevision($pending->id, $this->service(PendingRevisionRepository::class)->get($pending->id)->version);

        self::assertSame($upload['id'], \is_array($item->fields['notes'] ?? null) ? $item->fields['notes']['id'] : null);
    }

    public function testRestoringARevisionBringsBackItsFile(): void
    {
        $this->signIn();
        $item = $this->save(null, ['title' => 'History'], ['notes' => 'doc.pdf']);
        $notes = $item->fields['notes'] ?? null;
        self::assertIsArray($notes);
        $first = $this->connection()->fetchOne('SELECT id FROM quire.content_revision WHERE content_id = ? ORDER BY created_at, id LIMIT 1', [$item->id]);
        self::assertIsString($first);
        $item = $this->save($item, ['fields[notes][remove]' => '1']);
        $this->connection()->executeStatement('DELETE FROM quire.media_upload');

        $editor = $this->createUser('Grace Hopper', ['editor']);
        $item = $this->service(ContentWriter::class)->restoreRevision($item->id, $first, $item->version, $editor->id);

        self::assertSame($notes['id'], \is_array($item->fields['notes'] ?? null) ? $item->fields['notes']['id'] : null);
    }

    public function testATakedownWhileTheFieldIsRenamedRemovesTheFileUnderEveryName(): void
    {
        // "notes" renamed to "attachment" in the admin
        $parameter = self::getContainer()->getParameter(ContentTypeRegistry::PARAMETER);
        $notes = new ContentTypeRegistry(ContentTypesParameter::with($parameter, 'publication', new FieldDefinition('unused', 'string', 'site')))->get('publication')->fields['notes'];
        $types = ContentTypesParameter::with($parameter, 'publication', new FieldDefinition('attachment', $notes->type, $notes->owner, options: $notes->options, typeClass: $notes->typeClass, formerly: ['notes']), instead: 'notes');
        self::getContainer()->set(ContentTypeRegistry::class, new ContentTypeRegistry($types));

        $upload = $this->service(Uploads::class)->store(new UploadedFile($this->copy('doc.pdf', 'doc.pdf'), 'doc.pdf', 'application/pdf', null, true), $notes, $this->createUser('Ada Lovelace')->id);
        $item = $this->service(ContentWriter::class)->create(new CreateContent('publication', 'Renamed', fields: ['attachment' => $upload]));
        // Its value hasn't moved yet, though the record of its file has: the value and the record disagree on the name
        $this->connection()->executeStatement("UPDATE quire.content SET fields = jsonb_build_object('notes', fields -> 'attachment') WHERE id = ?", [$item->id]);

        $this->service(Takedown::class)->remove($upload['id'], 'Copyright notice');

        self::assertSame('{}', $this->connection()->fetchOne('SELECT fields::text FROM quire.content WHERE id = ?', [$item->id]), 'Gone under the old name: it can\'t come back.');
    }

    public function testAFileStaysWhenTheItemIsSavedAgain(): void
    {
        $this->signIn();
        $item = $this->save(null, ['title' => 'Kept', 'fields[cover][alt]' => 'First'], ['cover' => 'photo.png']);
        $id = \is_array($item->fields['cover'] ?? null) ? $item->fields['cover']['id'] : null;

        // A day later: past the upload's grace, the item's own file is still its to keep
        $this->connection()->executeStatement('DELETE FROM quire.media_upload');
        $item = $this->save($item, ['fields[cover][alt]' => 'Second']);

        self::assertIsArray($item->fields['cover'] ?? null);
        self::assertSame([$id, 'Second'], [$item->fields['cover']['id'], $item->fields['cover']['alt']]);

        $item = $this->save($item, ['fields[cover][remove]' => '1']);
        self::assertArrayNotHasKey('cover', $item->fields);
    }

    public function testATakedownRemovesTheFileFromTheItemAndItsHistory(): void
    {
        $this->signIn();
        $item = $this->save(null, ['title' => 'Consent withdrawn'], ['cover' => 'photo.jpg']);
        $item = $this->save($item, ['title' => 'Consent withdrawn, edited']);
        $cover = $item->fields['cover'] ?? null;
        self::assertIsArray($cover);
        $object = $this->object($cover);

        $heard = [];
        $this->service(EventDispatcherInterface::class)->addListener(ContentUpdated::class, static function (ContentUpdated $event) use (&$heard): void {
            $heard[] = [$event->content->id, $event->content->version - $event->before->version, \array_key_exists('cover', $event->content->fields)];
        });

        $uses = $this->service(Takedown::class)->remove($object->id, 'consent withdrawn');

        self::assertSame([[$item->id, 1, false]], $heard, 'Caches of lists hear of it; open editor forms get a conflict.');

        self::assertSame([$item->id], $uses['uses']->items);
        self::assertGreaterThan(0, $uses['uses']->revisions);
        self::assertArrayNotHasKey('cover', $this->service(ContentRepository::class)->get($item->id)->fields);
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.content_revision WHERE content_id = ? AND jsonb_exists(fields, \'cover\')', [$item->id]), 'History keeps no copy.');
        self::assertNull($this->service(ObjectStore::class)->find($object->id));
        $entry = $this->assertAudited(Takedown::AUDIT_ACTION, $object->id);
        self::assertSame('consent withdrawn', $entry->details['reason'] ?? null);
    }

    /**
     * Over post_max_size, PHP drops the whole form: the editor says why instead of "the form expired".
     */
    public function testAFormLargerThanTheServerAcceptsIsExplained(): void
    {
        $this->signIn();
        $this->client->request('POST', '/admin/content/publication/new', server: ['CONTENT_LENGTH' => '99999999', 'CONTENT_TYPE' => 'multipart/form-data; boundary=x']);

        self::assertResponseRedirects('/admin/content/publication/new');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'larger than the server accepts');
    }

    public function testSomeoneElsesUploadCantBePreviewed(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-07 01:00:00+00:00'));
        $admin = $this->signIn();
        $object = $this->service(ObjectStore::class)->store(FileField::PRIVATE_DISK, (string) file_get_contents(self::FIXTURES.'photo.png'));
        $this->connection()->insert('quire.media_upload', ['object_id' => $object->id, 'user_id' => $admin->id, 'name' => 'mine.png', 'uploaded_at' => '2026-12-07 00:00:00+00']);

        $this->client->request('GET', '/admin/media/preview/'.$object->id);
        self::assertResponseIsSuccessful('The uploader sees their own upload.');

        $this->signIn('editor');
        $this->client->request('GET', '/admin/media/preview/'.$object->id);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTemplatesGetAFilesUrlOnlyForThoseWhoMayHaveIt(): void
    {
        $this->signIn();
        $item = $this->save(null, ['title' => 'For templates'], ['cover' => 'photo.png', 'notes' => 'doc.pdf']);
        $runtime = $this->service(MediaRuntime::class);

        $this->signOut();
        $this->client->request('GET', '/');
        $cover = $runtime->file($item, 'cover');
        self::assertNotNull($cover);
        self::assertStringContainsString('/storage/'.FileField::PUBLIC_DISK.'/', (string) $cover['url'], 'A public image is served from its disk.');
        $notes = $runtime->file($item, 'notes');
        self::assertSame(['doc.pdf', null], [$notes['name'] ?? null, $notes['url'] ?? null], 'A private file has no URL for visitors.');
        self::assertNull($runtime->file($item, 'pdf'), 'An empty field has no file.');
    }

    public function testUploadsNoItemUsesAreForgottenAfterTheGracePeriod(): void
    {
        $this->signIn();
        $user = $this->connection()->fetchOne('SELECT id FROM quire.app_user WHERE username = \'admin\'');
        $object = $this->service(ObjectStore::class)->store(FileField::PRIVATE_DISK, (string) file_get_contents(self::FIXTURES.'doc.pdf'));
        $this->connection()->insert('quire.media_upload', ['object_id' => $object->id, 'user_id' => $user, 'name' => 'old.pdf', 'uploaded_at' => '2000-01-01 00:00:00+00']);

        $this->service(Uploads::class)->prune();

        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.media_upload WHERE object_id = ?', [$object->id]));
    }

    /**
     * Saves the editor's form: a new item, or the given one.
     *
     * @param array<string, string> $values
     * @param array<string, string> $files  Field name => fixture file
     */
    private function save(?Content $item, array $values, array $files = []): Content
    {
        $crawler = $this->client->request('GET', $item instanceof Content ? '/admin/content/publication/'.$item->id : '/admin/content/publication/new');
        $form = $this->form($crawler->filter('button[name=intent][value="save"]')->form());

        foreach ($values as $name => $value) {
            $form[$name] = $value;
        }

        foreach ($files as $field => $file) {
            $this->file($form, $field)->upload($this->copy($file, $file));
        }

        $this->client->submit($form);
        self::assertResponseRedirects(message: (string) $this->client->getResponse()->getContent());

        $id = $item->id ?? $this->connection()->fetchOne('SELECT id FROM quire.content WHERE type = \'publication\' ORDER BY id DESC LIMIT 1');
        self::assertIsString($id);

        return $this->service(ContentRepository::class)->get($id);
    }

    private function assertRefused(\Closure $write): void
    {
        try {
            $write();
            self::fail('The write was allowed.');
        } catch (InvalidContentException $e) {
            self::assertSame(['fields.notes'], array_keys($e->violations));
            self::assertStringContainsString('Choose the file again', $e->violations['fields.notes']);
        }
    }

    /**
     * A PDF uploaded by the user for the field, as the editor stores it.
     *
     * @return array<string, mixed>
     */
    private function upload(string $field, string $userId): array
    {
        $definition = $this->service(ContentTypeRegistry::class)->get('publication')->fields[$field];

        return $this->service(Uploads::class)->store(new UploadedFile($this->copy('doc.pdf', 'doc.pdf'), 'doc.pdf', 'application/pdf', null, true), $definition, $userId);
    }

    private function form(Form $form): Form
    {
        self::assertSame('multipart/form-data', $this->client->getCrawler()->filter('#editor-form, form[enctype]')->attr('enctype'), 'The editor sends files.');

        return $form;
    }

    private function file(Form $form, string $field): FileFormField
    {
        $input = $form['fields['.$field.'][file]'];
        self::assertInstanceOf(FileFormField::class, $input);

        return $input;
    }

    /**
     * A copy of a fixture under a name of its own: the browser kit sends the file's own name.
     */
    private function copy(string $fixture, string $as): string
    {
        $directory = sys_get_temp_dir().'/quire-media-test-'.bin2hex(random_bytes(4));
        mkdir($directory);
        copy(self::FIXTURES.$fixture, $directory.'/'.$as);

        return $directory.'/'.$as;
    }

    /**
     * @param array<mixed> $value
     */
    private function object(array $value): StoredObject
    {
        $object = \is_string($value['id'] ?? null) ? $this->service(ObjectStore::class)->find($value['id']) : null;
        self::assertInstanceOf(StoredObject::class, $object);

        return $object;
    }
}
