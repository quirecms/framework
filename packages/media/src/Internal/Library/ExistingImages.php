<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

use Quire\Content\Action\ContentAccess;
use Quire\Content\ContentFiles;
use Quire\Content\ContentRepository;
use Quire\Content\File\FileUse;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Media\FileField;

/**
 * The images that are on items and not in the library, e.g. those from before a site had one. Only images of
 * fields that share files with the library, which everyone can see by their address; never PDFs, as an
 * unpublished item's isn't public.
 *
 * @internal
 */
final readonly class ExistingImages
{
    /** The most images one go adds */
    public const int AT_ONCE = 500;

    public function __construct(
        private ContentTypeRegistry $types,
        private ContentFiles $uses,
        private ContentRepository $content,
        private LibraryFiles $files,
        private Library $library,
        private ContentAccess $access,
    ) {
    }

    /**
     * How many the person may add: those on at least one item they may edit. It stops counting past
     * {@see AT_ONCE}.
     */
    public function count(): int
    {
        return \count($this->found(forPerson: true));
    }

    /**
     * @param bool $forPerson Whether only images of items that the signed-in user may edit are added, so the
     *                        library never shows someone an item's image they couldn't see; the console adds all
     */
    public function add(?string $actorId, bool $forPerson): AddedImages
    {
        $found = $this->found($forPerson);

        return new AddedImages($this->library->addImages(\array_slice($found, 0, self::AT_ONCE, true), $actorId), \count($found) > self::AT_ONCE);
    }

    /**
     * @return array<string, array<mixed>> The fields' values, by the image's ID: one more than fit in one go at most
     */
    private function found(bool $forPerson): array
    {
        $fields = [];

        foreach ($this->types->all() as $type) {
            foreach ($type->fields as $name => $field) {
                if ($field->implementation() instanceof FileField && LibraryRules::gives($field) && \in_array('image', FileField::kinds($field), true)) {
                    $fields[$type->id][] = $name;
                }
            }
        }

        $uses = [];

        foreach ($this->uses->inFields($fields) as $use) {
            $uses[$use->objectId][] = $use;
        }

        $uses = array_intersect_key($uses, array_flip($this->files->missing(array_keys($uses))));
        $found = [];

        foreach (array_chunk($uses, 100, true) as $some) {
            $items = $this->content->findMany(array_map(static fn (FileUse $use): string => $use->contentId, array_merge(...array_values($some))));

            if ($forPerson) {
                $items = array_filter($items, $this->access->mayEdit(...));
            }

            foreach ($some as $id => $places) {
                foreach ($places as $use) {
                    $value = ($items[$use->contentId] ?? null)?->fields[self::field($use)] ?? null;

                    // As the item has it now: it may have been saved since
                    if (\is_array($value) && $id === ($value['id'] ?? null)) {
                        $found[$id] = $value;

                        break;
                    }
                }

                if (\count($found) > self::AT_ONCE) {
                    return $found;
                }
            }
        }

        return $found;
    }

    private static function field(FileUse $use): string
    {
        return substr($use->property, \strlen('fields.'));
    }
}
