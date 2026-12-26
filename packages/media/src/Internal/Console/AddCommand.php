<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Console;

use Quire\Content\ContentRepository;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Revision\PendingRevisionRepository;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Media\FileField;
use Quire\Media\Internal\Library\Library;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[AsCommand(name: 'quire:media:add', description: 'Adds the file of an item\'s field to the library, for other items to use too')]
final readonly class AddCommand
{
    public function __construct(
        private ContentRepository $content,
        private PendingRevisionRepository $pending,
        private ContentTypeRegistry $types,
        private Library $library,
        private LibraryConsole $console,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The item\'s ID')]
        string $item,
        #[Argument(description: 'The file field, e.g. "cover"')]
        string $field,
        #[Option(description: 'ID of changes to the item that have the file, when the item itself doesn\'t yet')]
        ?string $pending = null,
    ): int {
        return $this->console->run($io, function () use ($io, $item, $field, $pending): int {
            $content = $this->content->get($item);
            $changes = null === $pending ? null : $this->pending->get($pending);
            $definition = $this->types->get($content->type)->field($field);

            if (!$definition instanceof FieldDefinition || !$definition->implementation() instanceof FileField) {
                throw new \InvalidArgumentException(\sprintf('The item has no file field "%s".', $field));
            }

            if ($changes instanceof \Quire\Content\Revision\PendingRevision && $changes->contentId !== $content->id) {
                throw new \InvalidArgumentException('The changes are to another item.');
            }

            $file = $this->library->addFromField($changes->proposed->fields ?? $content->fields, $definition);
            $io->success(\sprintf('"%s" is in the library%s. Its ID is %s.', $file->name, $file->isTrashed() ? '\'s trash: restore it with quire:media:restore' : '', $file->id));

            return Command::SUCCESS;
        });
    }
}
