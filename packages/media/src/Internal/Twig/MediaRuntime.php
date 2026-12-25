<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Twig;

use Quire\Content\Content;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Media\FileField;
use Quire\Media\Internal\FileAccess;
use Quire\Media\Internal\Http\DownloadController;
use Quire\Media\Internal\Library\LibraryFiles;
use Quire\Storage\ObjectStore;
use Quire\Storage\StoredObject;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * quire_file(item, 'cover'): the file of an item's field, for templates.
 *
 * @internal
 */
final readonly class MediaRuntime implements RuntimeExtensionInterface
{
    public function __construct(
        private ContentTypeRegistry $types,
        private ObjectStore $objects,
        private UrlGeneratorInterface $urls,
        private FileAccess $access,
        private LibraryFiles $library,
    ) {
    }

    /**
     * The file, or null when the item has none in that field. Its "url" is null for a private file the
     * viewer may not have.
     *
     * @return array{url: ?string, name: string, type: string, size: int, width: ?int, height: ?int, alt: ?string}|null
     */
    public function file(Content $item, string $field): ?array
    {
        $definition = $this->types->has($item->type) ? $this->types->get($item->type)->field($field) : null;
        $value = $item->fields[$field] ?? null;

        if (!$definition instanceof FieldDefinition || !$definition->implementation() instanceof FileField || !\is_array($value) || !\is_string($value['id'] ?? null)) {
            return null;
        }

        $type = \is_string($value['type'] ?? null) ? $value['type'] : 'application/octet-stream';
        $name = \is_string($value['name'] ?? null) ? $value['name'] : 'file';

        if (FileField::PUBLIC_DISK === FileField::disk($definition, $type)) {
            $object = $this->objects->find($value['id']);
            $url = $object instanceof StoredObject ? $this->objects->url($object) : null;
        } else {
            $url = !FileField::isPrivate($definition) || $this->access->mayEdit($item)
                ? $this->urls->generate(DownloadController::ROUTE, ['id' => $item->id, 'field' => $field, 'name' => $name])
                : null;
        }

        return [
            'url' => $url,
            'name' => $name,
            'type' => $type,
            'size' => \is_int($value['size'] ?? null) ? $value['size'] : 0,
            'width' => \is_int($value['width'] ?? null) ? $value['width'] : null,
            'height' => \is_int($value['height'] ?? null) ? $value['height'] : null,
            // Its own text, "" for a decorative image, or the library's in the item's language
            'alt' => \is_string($value['alt'] ?? null) ? $value['alt'] : (isset($value['width']) ? $this->library->alt($value['id'], $item->locale) : null),
        ];
    }
}
