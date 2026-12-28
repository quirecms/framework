<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\LibraryFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use Quire\Media\Internal\Library\Library;
use Quire\Media\Internal\Library\LibraryFile;
use Quire\Media\Internal\Library\LibraryFiles;
use Quire\Media\Internal\Library\Thumbnails;
use Quire\Media\Internal\UploadLimit;
use Quire\Permission\Permissions;
use Quire\Storage\ObjectStore;
use Quire\Storage\StoredObject;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Quire\User\Role;
use Quire\User\User;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * What the library's script asks of the server: one file at a time with its small version, alt text as it's
 * typed, and a search in the editor's file field. The browser's side is in tests/Accessibility/library-script.mjs.
 */
final class MediaLibraryScriptTest extends ExtensionTestCase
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

    public function testAFileIsUploadedWithItsSmallVersion(): void
    {
        $this->signIn($this->writer());
        $answer = $this->send($this->fixture('photo.png', 'lake.png'), $this->fixture('photo.jpg', 'thumbnail'));
        self::assertResponseIsSuccessful();
        self::assertSame('“lake.png” is in the library.', $answer['message']);
        self::assertTrue($answer['new']);
        self::assertIsString($answer['url']);

        $lake = $this->named('lake.png');
        self::assertStringEndsWith('/admin/media?file='.$lake->id.'#media-file', $answer['url']);
        self::assertNotNull($lake->thumbnailId);
        $small = $this->object($lake->thumbnailId);
        self::assertStringNotContainsString('Ohrid', (string) stream_get_contents($this->service(ObjectStore::class)->read($small)), 'Its metadata is removed like any image\'s.');

        $page = $this->client->request('GET', '/admin/media');
        self::assertSame($this->service(ObjectStore::class)->url($small), $page->filter('.media-card img')->attr('src'));
        self::assertSame($this->service(ObjectStore::class)->url($this->object($lake->id)), $page->filter('.media-panel__picture')->attr('src'), 'The panel shows the file itself.');
    }

    public function testWhoeverSendsAKnownFileAgainDoesntChangeHowOthersSeeIt(): void
    {
        $photo = $this->inLibrary('photo.png', name: 'lake.png');
        $this->signIn($this->writer());
        $answer = $this->send($this->fixture('photo.png', 'again.png'), $this->fixture('photo.webp', 'thumbnail'));
        self::assertResponseIsSuccessful();
        self::assertSame('This file is already in the library as “lake.png”.', $answer['message']);
        self::assertFalse($answer['new']);
        self::assertIsString($answer['url']);
        self::assertStringContainsString('q=lake.png', $answer['url']);
        self::assertNull($this->libraryFile($photo->id)->thumbnailId);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notSmallImages(): iterable
    {
        yield 'a page' => ['<!doctype html><script>alert(1)</script>'];
        yield 'an SVG' => ['<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'];
        yield 'a GIF' => [(string) file_get_contents(self::FIXTURES.'anim.gif')];
        yield 'a PDF' => [(string) file_get_contents(self::FIXTURES.'doc.pdf')];
        yield 'a side too long' => [self::png(Thumbnails::MAX_SIDE + 1, 1)];
        yield 'a few bytes that say they\'re huge' => [self::png(60_000, 60_000)];
        yield 'too many bytes' => [self::png(2, 2).str_repeat('x', Thumbnails::MAX_BYTES)];
        yield 'cut off' => [substr(self::png(64, 48), 0, 40)];
        yield 'nothing' => [''];
    }

    #[DataProvider('notSmallImages')]
    public function testWhatIsntASmallImageIsLeftOut(string $bytes): void
    {
        $this->signIn('editor');
        $this->send($this->fixture('photo.png', 'lake.png'), $this->file($bytes, 'thumbnail'));
        self::assertResponseIsSuccessful('The file itself is in the library all the same.');
        $lake = $this->named('lake.png');
        self::assertNull($lake->thumbnailId);

        $this->thumbnail($lake->id, $this->file($bytes, 'thumbnail'));
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->libraryFile($lake->id)->thumbnailId);
    }

    public function testOnlyWhoManagesTheLibraryGivesAnImageASmallVersionAndOnlyOnce(): void
    {
        $photo = $this->inLibrary('photo.png');
        $pdf = $this->inLibrary('doc.pdf', 'handout', 'terms.pdf');
        $this->signIn($this->writer());
        $this->thumbnail($photo->id, $this->fixture('photo.webp', 'thumbnail'));
        self::assertResponseStatusCodeSame(403);

        $this->signIn('editor');
        $this->client->request('POST', '/admin/media/'.$photo->id.'/thumbnail', ['_token' => 'forged'], ['thumbnail' => $this->fixture('photo.webp', 'thumbnail')]);
        self::assertResponseStatusCodeSame(403);

        $this->thumbnail($photo->id, $this->fixture('photo.webp', 'thumbnail'));
        self::assertResponseIsSuccessful();
        $given = $this->libraryFile($photo->id)->thumbnailId;
        self::assertNotNull($given);
        self::assertSame(['picture' => $this->service(ObjectStore::class)->url($this->object($given))], $this->answer());

        // Another for the same image, one for a PDF, one for a file that isn't there
        foreach ([$photo->id, $pdf->id, '01890000-0000-7000-8000-000000000000'] as $id) {
            $this->thumbnail($id, $this->fixture('photo.jpg', 'thumbnail'));
            self::assertResponseStatusCodeSame(409);
        }

        self::assertSame($given, $this->libraryFile($photo->id)->thumbnailId);
        self::assertNull($this->libraryFile($pdf->id)->thumbnailId);
    }

    public function testAnImageIsntItsOwnSmallVersion(): void
    {
        $photo = $this->inLibrary('photo.png');
        $this->signIn('editor');
        $this->thumbnail($photo->id, $this->fixture('photo.png', 'thumbnail'));
        self::assertResponseStatusCodeSame(409);
        self::assertNull($this->libraryFile($photo->id)->thumbnailId);
    }

    public function testTheGridAsksOnlyWhoManagesItForMissingSmallVersions(): void
    {
        $photo = $this->inLibrary('photo.png');
        $this->connection()->executeStatement('UPDATE quire.media_file SET width = 4000, height = 3000 WHERE object_id = ?', [$photo->id]);
        $this->signIn('editor');
        $card = $this->client->request('GET', '/admin/media')->filter('[data-media-thumbnails-target=image]');
        self::assertSame(['/admin/media/'.$photo->id.'/file', '/admin/media/'.$photo->id.'/thumbnail'], [$card->attr('data-file'), $card->attr('data-to')]);
        $this->signIn($this->writer());
        self::assertCount(0, $this->client->request('GET', '/admin/media')->filter('[data-media-thumbnails-target], [data-controller=media-thumbnails]'));
    }

    public function testARefusedFileIsAnsweredWithTheReason(): void
    {
        $this->signIn('editor');
        $answer = $this->send($this->fixture('script.svg', 'evil.svg'));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Only images', $this->text($answer, 'message'));
        self::assertArrayNotHasKey('url', $answer);

        $photo = $this->inLibrary('photo.png', name: 'lake.png');
        $this->service(Library::class)->trash($photo->id);
        $answer = $this->send($this->fixture('photo.png', 'again.png'));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('trash as “lake.png”', $this->text($answer, 'message'));

        $this->client->request('POST', '/admin/media/upload', ['_token' => 'forged'], ['files' => [$this->fixture('photo.webp', 'x.webp')]], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/media/upload', server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_LENGTH' => '99999999', 'CONTENT_TYPE' => 'multipart/form-data; boundary=x']);
        self::assertResponseStatusCodeSame(413);
        self::assertStringContainsString('larger than', $this->text($this->answer(), 'message'));
    }

    public function testFilesSentOneByOneCountTowardsTheHoursLimit(): void
    {
        $user = $this->signIn('editor');
        $limit = $this->service(UploadLimit::class);

        foreach (range(1, UploadLimit::PER_HOUR) as $_) {
            self::assertTrue($limit->accepts($user->id));
        }

        $answer = $this->send($this->fixture('photo.png', 'lake.png'));
        self::assertResponseStatusCodeSame(429);
        self::assertStringContainsString('many files in the last hour', $this->text($answer, 'message'));
        self::assertSame(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.media_file'));
    }

    public function testAltTextIsSavedAsItsTyped(): void
    {
        $photo = $this->inLibrary('photo.png', name: 'lake.png');
        $this->signIn('editor');
        $answer = $this->describe($photo, ['alt' => ['en' => 'A lake']]);
        self::assertResponseIsSuccessful();
        self::assertSame(['lake.png', 'Alt text saved'], [$answer['name'], $answer['message']]);
        self::assertStringNotContainsString('no alt text', $this->text($answer, 'card'));
        self::assertSame(['en' => 'A lake'], $this->libraryFile($photo->id)->alt);

        // Typed on: one entry for all of it
        $this->describe($photo, ['alt' => ['en' => 'A lake at dusk']]);
        self::assertSame(['en' => 'A lake at dusk'], $this->libraryFile($photo->id)->alt);
        self::assertCount(1, $this->audited('quire-media.file_described'));

        // A name on its own leaves the text, and keeps the ending of what the file is
        $answer = $this->describe($photo, ['name' => 'dusk.exe']);
        self::assertSame(['dusk.png', 'Saved.'], [$answer['name'], $answer['message']]);
        self::assertSame(['en' => 'A lake at dusk'], $this->libraryFile($photo->id)->alt);

        $answer = $this->describe($photo, ['alt' => ['en' => '']]);
        self::assertResponseIsSuccessful('Nothing shows it, so nothing is asked.');
        self::assertStringContainsString('no alt text', $this->text($answer, 'card'));
        self::assertSame([], $this->client->request('GET', '/admin/media')->filter('.q-notice--success')->each(static fn (Crawler $notice): string => $notice->text()), 'Nothing is left to be said on the next page.');
    }

    public function testATextThatItemsRelyOnIsRemovedOnlyWhenAskedFor(): void
    {
        $photo = $this->inLibrary('photo.png');
        $this->service(Library::class)->describe($photo->id, null, ['en' => 'A lake']);
        $this->brochure('Spring', ['cover' => $this->valueOf($photo)]);
        $this->signIn('editor');
        $answer = $this->describe($photo, ['alt' => ['en' => ' ']]);
        self::assertResponseStatusCodeSame(409);
        self::assertTrue($answer['clear']);
        self::assertStringContainsString('1 item shows this text and would have none', $this->text($answer, 'message'));
        self::assertSame(['en' => 'A lake'], $this->libraryFile($photo->id)->alt);

        $this->describe($photo, ['alt' => ['en' => ''], 'clear' => '1']);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->libraryFile($photo->id)->alt);
    }

    public function testATextThatCantBeSavedIsAnsweredWithTheReason(): void
    {
        $photo = $this->inLibrary('photo.png');
        $this->signIn('editor');
        $answer = $this->describe($photo, ['alt' => ['en' => str_repeat('x', 1001)]]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('at most 1', $this->text($answer, 'message'));

        $this->signIn($this->writer());
        $this->describe($photo, ['alt' => ['en' => 'Mine now']]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->libraryFile($photo->id)->alt);
    }

    public function testTheFileFieldSearchesWhatItTakes(): void
    {
        $lake = $this->inLibrary('photo.png', name: 'lake.png');
        $dusk = $this->inLibrary('photo.webp', name: 'dusk.webp');
        $gone = $this->inLibrary('photo.jpg', name: 'lake-gone.jpg');
        $terms = $this->inLibrary('doc.pdf', 'handout', 'lake.pdf');
        $library = $this->service(Library::class);
        $library->describe($dusk->id, null, ['en' => 'A lake']);
        $library->trash($gone->id);
        $private = $this->uploaded('doc.pdf', 'notes', type: 'publication', name: 'lake-secret.pdf');
        $this->content('publication', 'Report')->fields(['notes' => $private])->create();

        $this->signIn('member');
        $this->client->request('GET', '/admin/media/choices?kinds=image&q=lake');
        self::assertNotSame(200, $this->client->getResponse()->getStatusCode());

        $this->signIn($this->writer());
        $found = fn (string $query): array => $this->client->request('GET', '/admin/media/choices?'.$query)->filter('input')->extract(['value']);
        self::assertSame([$dusk->id, $lake->id], $found('kinds=image&q=LAKE'));
        self::assertSelectorExists('[data-found="2 files match."]');
        self::assertSame([$terms->id], $found('kinds=pdf&q=lake'));
        self::assertSame([$terms->id, $dusk->id, $lake->id], $found('kinds=image,pdf&q=lake'));
        self::assertSame([$dusk->id, $lake->id], $found('kinds=image'));
        self::assertSame([], $found('kinds=image&q=nothing'));
        self::assertSelectorExists('[data-found="No files match."]');
        self::assertSame([], $found('kinds=other&q=lake'));
        self::assertSame([], $found('q=lake'));
    }

    public function testAFileFromTheListAndANameAreRefusedTogether(): void
    {
        $lake = $this->inLibrary('photo.png', name: 'lake.png');
        $dusk = $this->inLibrary('photo.webp', name: 'dusk.webp');
        $item = $this->brochure('Spring', ['cover' => $this->valueOf($lake)]);
        $this->signIn('editor');
        $page = $this->client->request('GET', '/admin/content/brochure/'.$item->id);
        self::assertSame('Keep “lake.png”', $page->filter('.media-field__none')->eq(0)->text());
        self::assertSame('None', $page->filter('.media-field__none')->eq(1)->text());

        $form = $page->filter('button[name=intent][value="save"]')->form();
        $values = $form->getPhpValues();
        self::assertIsArray($values['fields']);
        self::assertIsArray($values['fields']['cover']);
        $values['fields']['cover'] = [...$values['fields']['cover'], 'choose' => $dusk->id, 'named' => 'lake.png'];
        $page = $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseIsUnprocessable();
        self::assertStringContainsString('Choose a file from the list or type a name, not both.', $page->filter('body')->text());
        self::assertSame($dusk->id, $page->filter('input[name="fields[cover][choose]"][checked]')->attr('value'), 'Both are still there to choose from.');
        self::assertStringContainsString('lake.png', $page->filter('.media-field__current')->first()->text());
    }

    public function testTheNextFileIsShownAfterADeletion(): void
    {
        $files = [];

        foreach (['a', 'b', 'c'] as $name) {
            $files[$name] = $this->inLibrary('doc.pdf', 'handout', $name.'.pdf');
        }

        $this->signIn('editor');
        // Newest first: c, b, a
        $shown = function (string $name, string $query = '') use ($files): string {
            $page = $this->client->request('GET', '/admin/media?file='.$files[$name]->id.'&ask=delete'.$query);
            $this->client->submit($page->filter('button[value=trash]')->form());
            self::assertResponseRedirects();
            $page = $this->client->followRedirect();

            return $page->filter('#media-file, #media-empty')->text();
        };
        self::assertSame('a.pdf', $shown('b'));
        self::assertSame('c.pdf', $shown('a'), 'There\'s none after the last one.');
        self::assertStringContainsString('No files of this kind yet', $shown('c', '&show=pdfs'));
    }

    public function testTheTrashSaysWhenAFileIsDeletedForGood(): void
    {
        $gone = $this->inLibrary('photo.png');
        $this->service(Library::class)->trash($gone->id);
        $this->connection()->executeStatement('UPDATE quire.media_file SET trashed_at = \'2026-01-10 12:00:00+00\' WHERE object_id = ?', [$gone->id]);
        $this->signIn('editor');
        $page = $this->client->request('GET', '/admin/media?show=trash');
        self::assertStringContainsString('deleted for good on 9 February 2026', $page->filter('.media-panel')->text());
    }

    /**
     * @return array<string, mixed>
     */
    private function send(UploadedFile $file, ?UploadedFile $thumbnail = null): array
    {
        $this->client->request('POST', '/admin/media/upload', ['_token' => $this->token()], ['files' => [$file], ...$thumbnail instanceof UploadedFile ? ['thumbnail' => $thumbnail] : []], ['HTTP_ACCEPT' => 'application/json']);

        return $this->answer();
    }

    private function thumbnail(string $id, UploadedFile $file): void
    {
        $this->client->request('POST', '/admin/media/'.$id.'/thumbnail', ['_token' => $this->token()], ['thumbnail' => $file], ['HTTP_ACCEPT' => 'application/json']);
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function describe(LibraryFile $file, array $values): array
    {
        $this->client->request('POST', '/admin/media/'.$file->id, ['_token' => $this->token(), 'do' => 'describe', ...$values], server: ['HTTP_ACCEPT' => 'application/json']);

        return 403 === $this->client->getResponse()->getStatusCode() ? [] : $this->answer();
    }

    private function token(): string
    {
        return (string) $this->client->request('GET', '/admin/media')->filter('.media-upload input[name=_token]')->attr('value');
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(): array
    {
        /** @var array<string, mixed> $answer */
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return $answer;
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function text(array $answer, string $name): string
    {
        $text = $answer[$name] ?? null;
        self::assertIsString($text);

        return $text;
    }

    private function fixture(string $fixture, string $name): UploadedFile
    {
        return $this->file((string) file_get_contents(self::FIXTURES.$fixture), $name);
    }

    private function file(string $bytes, string $name): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'quire-library-script-');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, null, null, true);
    }

    /**
     * A PNG of one color; for sides too long to draw, one that only says it has them.
     */
    private static function png(int $width, int $height): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $rows = $width * $height > 1_000_000 ? '' : str_repeat("\0".str_repeat("\x7F", $width), $height);

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 0, 0, 0, 0)).$chunk('IDAT', (string) gzcompress($rows)).$chunk('IEND', '');
    }

    private function writer(): User
    {
        $this->service(Permissions::class)->grant(Role::MEMBER, ['quire.admin.access', 'content.brochure.edit_own']);

        return $this->createUser('Ada', [Role::MEMBER], username: 'ada');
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

    private function object(string $id): StoredObject
    {
        return $this->service(ObjectStore::class)->find($id) ?? self::fail('Not stored.');
    }
}
