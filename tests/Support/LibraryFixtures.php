<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Quire\Content\Command\CreateContent;
use Quire\Content\Content;
use Quire\Content\ContentWriter;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Media\Internal\Library\Library;
use Quire\Media\Internal\Library\LibraryFile;
use Quire\Media\Internal\Uploads;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Uploads and library files of quire/media, for its tests. For use in an ExtensionTestCase with the media
 * fixture's brochures.
 */
trait LibraryFixtures
{
    /**
     * A file uploaded for a field, as the editor stores it.
     *
     * @param string $fixture One of quire/media's fixtures; PDFs with different names are different files
     *
     * @return array<string, mixed>
     */
    private function uploaded(string $fixture, string $field, ?string $userId = null, string $type = 'brochure', ?string $name = null): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'quire-library-');
        $bytes = (string) file_get_contents(__DIR__.'/../../packages/media/tests/Fixtures/'.$fixture);
        file_put_contents($path, str_ends_with($fixture, '.pdf') && null !== $name ? $bytes."\n% ".$name."\n" : $bytes);

        return $this->service(Uploads::class)->store(new UploadedFile($path, $name ?? $fixture, null, null, true), $this->field($field, $type), $userId);
    }

    private function inLibrary(string $fixture, string $field = 'cover', ?string $name = null): LibraryFile
    {
        return $this->service(Library::class)->addFromField([$field => $this->uploaded($fixture, $field, name: $name)], $this->field($field));
    }

    /**
     * What a field's value is for a file of the library.
     *
     * @param array<string, mixed> $more
     *
     * @return array<string, mixed>
     */
    private function valueOf(LibraryFile $file, array $more = []): array
    {
        return ['id' => $file->id, 'name' => $file->name, 'type' => $file->type, 'size' => $file->size, ...null === $file->width ? [] : ['width' => $file->width, 'height' => $file->height], ...$more];
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function brochure(string $title, array $fields, ?string $actorId = null, string $body = ''): Content
    {
        return $this->service(ContentWriter::class)->create(new CreateContent('brochure', $title, body: $body, fields: $fields, actorId: $actorId));
    }

    private function field(string $name, string $type = 'brochure'): FieldDefinition
    {
        return $this->service(ContentTypeRegistry::class)->get($type)->fields[$name];
    }
}
