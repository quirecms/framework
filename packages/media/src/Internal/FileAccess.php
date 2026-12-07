<?php

declare(strict_types=1);

namespace Quire\Media\Internal;

use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Event\ContentViewing;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Media\FileField;
use Quire\User\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;

/**
 * Who gets an item's file: whoever may see the item, as its page decides, and for private fields and
 * items that aren't public, only those who may edit the item.
 *
 * @internal
 */
final readonly class FileAccess
{
    public function __construct(
        private ContentRepository $content,
        private ContentTypeRegistry $types,
        private Security $security,
        private EventDispatcherInterface $dispatcher,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The item's file field of this name, when the item exists and the viewer may have its file.
     *
     * @return array{Content, FieldDefinition, array<mixed>}|null The item, the field and its value
     */
    public function file(string $contentId, string $fieldName, Request $request): ?array
    {
        $item = 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $contentId) ? $this->content->find($contentId) : null;

        if (!$item instanceof Content || $item->isTrashed() || !$this->types->has($item->type)) {
            return null;
        }

        $field = $this->types->get($item->type)->field($fieldName);
        $value = $item->fields[$fieldName] ?? null;

        if (!$field instanceof FieldDefinition || !$field->implementation() instanceof FileField || !\is_array($value) || !\is_string($value['id'] ?? null)) {
            return null;
        }

        // A withheld file goes to visitors only the way an extension delivers it, if one does; never from here
        return $this->mayEdit($item) || (!FileField::isPrivate($field) && !$field->isWithheld($item->fields) && $this->maySee($item, $request)) ? [$item, $field, $value] : null;
    }

    public function mayEdit(Content $item): bool
    {
        $user = $this->security->getUser();

        return $this->security->isGranted(\sprintf('content.%s.edit_any', $item->type), $item)
            || ($user instanceof User && $item->authorId === $user->id && $this->security->isGranted(\sprintf('content.%s.edit_own', $item->type), $item));
    }

    /**
     * Whether the viewer may see the item's page, decided as the page decides: it's public, they may view
     * its type, the type's query finds it for them (extensions' visibility rules), and no extension hides
     * it when viewed.
     */
    private function maySee(Content $item, Request $request): bool
    {
        if (!$item->isPublic($this->clock->now()) || !$this->security->isGranted(\sprintf('content.%s.view', $item->type))) {
            return false;
        }

        if (!$this->content->query($item->type)->where('id', '=', $item->id)->first() instanceof Content) {
            return false;
        }

        $event = new ContentViewing($item, $request);
        $this->dispatcher->dispatch($event);

        return !$event->isDenied();
    }
}
