<?php

declare(strict_types=1);

namespace Quire\Content\Type\Console;

use Quire\Content\Type\ContentTypeRegistry;
use Quire\Content\Type\Exception\UnknownContentTypeException;
use Quire\Content\Type\GroupDefinition;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'quire:content-type:show', description: 'Show a content type and its fields')]
final readonly class ShowContentTypeCommand
{
    public function __construct(
        private ContentTypeRegistry $registry,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The type ID, e.g. post')]
        string $type,
    ): int {
        try {
            $definition = $this->registry->get($type);
        } catch (UnknownContentTypeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->definitionList(
            ['Type' => $definition->id],
            ['Label' => \sprintf('%s / %s', $definition->label, $definition->pluralLabel)],
            ['Capabilities' => implode(', ', $definition->capabilities)],
            ['Permalink' => $definition->urls ?? $definition->permalink],
            ['Sorted by' => $definition->sortField.' '.$definition->sortDirection],
            ['Registered by' => $definition->owner],
        );

        if ([] === $definition->fields) {
            $io->note('The type has no fields.');

            return Command::SUCCESS;
        }

        $rows = [];

        foreach ($definition->fields as $field) {
            $group = null === $field->group ? null : $definition->group($field->group);
            $kind = $group instanceof GroupDefinition ? array_key_first($group->onlyWhen) : null;
            $rules = array_filter([
                null === $kind ? null : \sprintf('only for %s %s', $kind, implode(', ', $group->onlyWhen[$kind])),
                $field->required ? 'required' : null,
                [] === $field->choices ? null : 'one of '.implode(', ', $field->choices),
                null === $field->min ? null : 'min '.$field->min,
                null === $field->max ? null : 'max '.$field->max,
                null === $field->maxLength ? null : 'max length '.$field->maxLength,
                $field->sortable ? 'sortable' : null,
                $field->filterable ? 'filterable' : null,
                ...array_map(static fn (string $option, mixed $value): string => $option.' '.json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), array_keys($field->options), $field->options),
            ]);

            $rows[] = [
                $field->name,
                $field->type,
                $field->group ?? '',
                implode(', ', $rules),
                null === $field->default ? '' : json_encode($field->default, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
                $field->owner,
            ];
        }

        $io->table(['Field', 'Type', 'Group', 'Rules', 'Default', 'Declared by'], $rows);

        return Command::SUCCESS;
    }
}
