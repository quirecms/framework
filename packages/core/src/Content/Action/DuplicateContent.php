<?php

declare(strict_types=1);

namespace Quire\Content\Action;

use Quire\Action\ActionDefinition;
use Quire\Action\ActionInterface;
use Quire\Action\Arguments;
use Quire\Action\Parameter;
use Quire\Action\ParameterType;
use Quire\Content\Command\CreateContent as CreateContentCommand;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\ContentWriter;
use Quire\Content\Revision\PendingRevisionRepository;
use Quire\Content\Revision\Snapshot;
use Quire\Content\Status;

/**
 * "content.duplicate": a new draft made from an item as the person sees it in the editor: their own
 * changes when they have some and the item takes them ({@see Content::takesPendingChanges()}), else the
 * item. Same type, language, parent, page and fields; their own as author; its slug from its title,
 * made unique; a translation of nothing. Recorded as "content.duplicated", which is undone by moving
 * the copy to the trash. Not from the trash: it's restored first.
 *
 * It takes both the right to create items of the type and to see the item: a copy shows what it copies.
 *
 * @internal
 */
final readonly class DuplicateContent implements ActionInterface
{
    public function __construct(
        private ContentRepository $repository,
        private PendingRevisionRepository $pending,
        private ContentWriter $writer,
        private ContentAccess $access,
    ) {
    }

    public function definition(): ActionDefinition
    {
        return new ActionDefinition('Duplicate an item', [
            new Parameter('content', ParameterType::Content, 'Item'),
            new Parameter('title', ParameterType::Text, 'Title of the copy', required: false),
            new Parameter('title_format', ParameterType::Text, 'Title of the copy, with {title} where the item\'s goes, e.g. in the admin\'s language', required: false),
        ]);
    }

    public function denied(Arguments $arguments): ?string
    {
        $item = $this->repository->get($arguments->string('content'));

        return match (true) {
            !$this->access->may($item->type, 'create') => 'You may not create items of this type.',
            !$this->maySee($item) => 'You may not see this item.',
            // Only to those who may see it: the refusal says where it is
            $item->isTrashed() => 'This item is in the trash; restore it first to copy it.',
            default => null,
        };
    }

    /**
     * As the site shows it: what's published to those who may view the type, the rest (the trash too)
     * to those who may preview it or edit it.
     */
    private function maySee(Content $item): bool
    {
        return Status::PUBLISHED === $item->status && !$item->isTrashed()
            ? $this->access->may($item->type, 'view', $item)
            : $this->access->may($item->type, 'view_drafts', $item) || $this->access->mayEdit($item);
    }

    public function run(Arguments $arguments): Content
    {
        $item = $this->repository->get($arguments->string('content'));
        $actor = $this->access->actorId();
        $own = null === $actor || !$item->takesPendingChanges() ? null : ($this->pending->forContent($item->id, $actor)[0] ?? null);
        $source = null === $own ? Snapshot::of($item) : $own->proposed;

        return $this->writer->create(new CreateContentCommand(
            type: $item->type,
            title: $arguments->optionalString('title') ?? str_replace('{title}', $source->title, $arguments->optionalString('title_format') ?? '{title} (copy)'),
            body: $source->body,
            bodyFormat: $source->bodyFormat,
            locale: $item->locale,
            excerpt: $source->excerpt,
            fields: $source->fields,
            parentId: $item->parentId,
            authorId: $actor,
            actorId: $actor,
            hasPage: $item->hasPage,
            copyOf: $item->id,
        ));
    }

    public function commandLine(Arguments $arguments): ?string
    {
        return null;
    }
}
