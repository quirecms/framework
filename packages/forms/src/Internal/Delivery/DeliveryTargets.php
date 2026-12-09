<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Delivery;

use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Field\HoldsStorageObjectsInterface;
use Quire\Content\Permalink\Permalinks;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Permission\Internal\AsVisitor;
use Quire\Storage\ObjectStore;
use Quire\Storage\StorageDisks;
use Quire\Storage\StoredObject;

/**
 * Finds the file a form delivers, every time it's asked for, as a visitor would: the item must be
 * published and theirs to see, the field a kind that holds stored files and withheld on this item (so
 * the file isn't also served directly), and its file on a private disk (a public one has a lasting URL
 * anyone can share, so asking for an address would protect nothing).
 * Only core is used: whichever extension provides the field type.
 *
 * @internal
 */
final readonly class DeliveryTargets
{
    public function __construct(
        private ContentRepository $content,
        private ContentTypeRegistry $types,
        private ObjectStore $objects,
        private StorageDisks $disks,
        private AsVisitor $asVisitor,
        private Permalinks $permalinks,
    ) {
    }

    /**
     * @param string      $field The field, by its name or one it had (a link sent before a rename still works)
     * @param string|null $type  The type the item must be of: the form's declaration, when one is shown or sent
     */
    public function find(string $contentId, string $field, ?string $type = null): ?DeliveryTarget
    {
        $item = 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $contentId) ? $this->content->find($contentId) : null;

        if (!$item instanceof Content || !$this->types->has($item->type) || (null !== $type && $type !== $item->type)) {
            return null;
        }

        // Published and visible to anyone, by every visibility rule
        $visible = $this->asVisitor->run(fn (): ?Content => $this->content->query($item->type)->published()->where('id', $contentId)->first());

        if (!$visible instanceof Content) {
            return null;
        }

        $definition = $this->field($item->type, $field);
        $implementation = $definition?->implementation();

        // Withheld here, so the gate isn't a detour around a file anyone may download directly. An item
        // without a page of its own has no form to ask for it on.
        if (!$this->permalinks->hasPage($visible) || !$definition instanceof FieldDefinition || !$implementation instanceof HoldsStorageObjectsInterface || !$definition->isWithheld($visible->fields)) {
            return null;
        }

        $value = $visible->fields[$definition->name] ?? null;
        $ids = $implementation->objectIds($value, $definition);
        $object = 1 === \count($ids) ? $this->objects->find($ids[0]) : null;

        if (!$object instanceof StoredObject || !$this->disks->has($object->disk) || $this->disks->get($object->disk)->public) {
            return null;
        }

        return new DeliveryTarget($contentId, $definition->name, $visible->title, $this->permalinks->url($visible), $object, $this->downloadAs($value, $visible, $object));
    }

    /**
     * The field by its name, or by a name it had: a link sent before a rename still works.
     */
    private function field(string $type, string $name): ?FieldDefinition
    {
        $fields = $this->types->get($type)->fields;

        if (isset($fields[$name])) {
            return $fields[$name];
        }

        foreach ($fields as $field) {
            if (\in_array($name, $field->formerly, true)) {
                return $field;
            }
        }

        return null;
    }

    private function downloadAs(mixed $value, Content $item, StoredObject $object): string
    {
        // File fields commonly keep the uploaded file's name; otherwise the item's slug
        if (\is_array($value) && \is_string($value['name'] ?? null) && '' !== trim($value['name'])) {
            return $value['name'];
        }

        $extension = match ($object->mimeType) {
            'application/pdf' => '.pdf',
            default => '',
        };

        return ('' === $item->slug ? 'download' : $item->slug).$extension;
    }
}
