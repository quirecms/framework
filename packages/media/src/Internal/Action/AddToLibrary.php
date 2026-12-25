<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Action;

use Quire\Action\ActionDefinition;
use Quire\Action\ActionInterface;
use Quire\Action\Arguments;
use Quire\Action\CommandLine;
use Quire\Action\Parameter;
use Quire\Action\ParameterType;
use Quire\Content\Action\ContentAccess;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Revision\PendingRevision;
use Quire\Content\Revision\PendingRevisionRepository;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Media\FileField;
use Quire\Media\Internal\Library\Library;
use Quire\Media\Internal\Library\LibraryFile;

/**
 * "quire-media.add": add the file of an item's field to the library, for others to use too; or of changes
 * to the item, as they're saved. The file is always named by where it is, never by its ID, so nobody can
 * add one they've only seen the ID of.
 *
 * @internal
 */
final readonly class AddToLibrary implements ActionInterface
{
    public function __construct(
        private ContentRepository $content,
        private PendingRevisionRepository $pending,
        private ContentTypeRegistry $types,
        private ContentAccess $access,
        private Library $library,
        private Refusals $refusals,
    ) {
    }

    public function definition(): ActionDefinition
    {
        return new ActionDefinition('Add a file to the library', [
            new Parameter('content', ParameterType::Content, 'Item'),
            new Parameter('field', ParameterType::Text, 'File field'),
            new Parameter('pending_revision', ParameterType::PendingRevision, 'Changes to the item that have the file', required: false),
        ], command: 'quire:media:add');
    }

    public function denied(Arguments $arguments): ?string
    {
        $item = $this->content->get($arguments->string('content'));
        $pending = $this->changes($arguments, $item);

        $may = $pending instanceof PendingRevision
            ? ($this->access->isOwn($pending) && $this->access->mayEdit($item)) || $this->access->may($item->type, 'edit_any', $item)
            : $this->access->mayEdit($item);

        return $may ? null : 'Adding a file to the library takes the right to change the item that has it.';
    }

    public function run(Arguments $arguments): LibraryFile
    {
        $item = $this->content->get($arguments->string('content'));
        $name = $arguments->string('field');
        $field = $this->types->get($item->type)->field($name);

        if (!$field instanceof FieldDefinition || !$field->implementation() instanceof FileField) {
            throw new \InvalidArgumentException(\sprintf('The item has no file field "%s".', $name));
        }

        return $this->refusals->explained(fn (): LibraryFile => $this->library->addFromField($this->changes($arguments, $item)->proposed->fields ?? $item->fields, $field, $this->access->actorId()));
    }

    public function commandLine(Arguments $arguments): string
    {
        return CommandLine::of('quire:media:add', [$arguments->string('content'), $arguments->string('field')], ['pending' => $arguments->optionalString('pending_revision')]);
    }

    private function changes(Arguments $arguments, Content $item): ?PendingRevision
    {
        $id = $arguments->optionalString('pending_revision');
        $pending = null === $id ? null : $this->pending->get($id);

        return $pending instanceof PendingRevision && $pending->contentId !== $item->id ? throw new \InvalidArgumentException('The changes are to another item.') : $pending;
    }
}
