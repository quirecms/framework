<?php

declare(strict_types=1);

namespace Quire\Content\Internal;

use Quire\Content\Field\FieldDefinition;
use Quire\Content\Field\FieldType;
use Quire\Content\Type\ContentTypeDefinition;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Content\Type\GroupDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

/**
 * Checks declared field groups once every extension has declared its types and fields: a group with a
 * condition (Extend\ContentType::group(onlyWhen:)) names an enum field of the type and choices of it,
 * that field isn't itself shown only sometimes, all of a type's conditions name the same field (one field
 * decides an item's kind: the editor follows one), and every declared group is used by a field. Another
 * extension may add the condition's field, so this can't be checked while one extension declares.
 *
 * @internal
 */
final class FieldGroupsPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        /** @var array<string, array<string, mixed>> $types */
        $types = $container->getParameterBag()->all()[ContentTypeRegistry::PARAMETER] ?? [];

        foreach ($types as $data) {
            $type = ContentTypeDefinition::fromArray($data);

            foreach ($type->groups as $group) {
                $error = $this->problem($type, $group);

                if (null !== $error) {
                    throw new InvalidArgumentException(\sprintf('[%s] Extend\ContentType("%s")::group("%s"): %s', $group->owner, $type->id, $group->name, $error));
                }
            }

            $this->assertOneField($type);
        }
    }

    private function assertOneField(ContentTypeDefinition $type): void
    {
        $first = null;

        foreach ($type->groups as $group) {
            foreach (array_keys($group->onlyWhen) as $name) {
                $first ??= [$name, $group];

                if ($name !== $first[0]) {
                    throw new InvalidArgumentException(\sprintf('[%s] Extend\ContentType("%s")::group("%s"): field groups of "%s" depend on "%s" (group "%s") and "%s": one field decides which groups apply. Make every group depend on the same one.', $group->owner, $type->id, $group->name, $type->id, $first[0], $first[1]->name, $name));
                }
            }
        }
    }

    private function problem(ContentTypeDefinition $type, GroupDefinition $group): ?string
    {
        if ([] === array_filter($type->fields, static fn (FieldDefinition $field): bool => $group->name === $field->group)) {
            return 'No field of the type is in it. Give its fields "group: \''.$group->name.'\'", or leave the group out.';
        }

        foreach ($group->onlyWhen as $name => $choices) {
            $kind = $type->field($name);
            $kindGroup = null === $kind?->group ? null : $type->group($kind->group);
            $unknown = $kind instanceof FieldDefinition ? array_filter($choices, static fn (string|int $choice): bool => !\in_array((string) $choice, array_map(strval(...), $kind->choices), true)) : [];

            return match (true) {
                !$kind instanceof FieldDefinition => \sprintf('It applies when "%s" has some values, but the type has no field "%s". Its fields: %s.', $name, $name, implode(', ', array_keys($type->fields))),
                FieldType::Enum->value !== $kind->type => \sprintf('"%s" is a field of type "%s": a group applies to the choices of an enum field.', $name, $kind->type),
                $group->name === $kind->group => \sprintf('"%s" is in the group itself: it would hide the field that shows it.', $name),
                $kindGroup instanceof GroupDefinition && [] !== $kindGroup->onlyWhen => \sprintf('"%s" is in the group "%s", which is itself shown only sometimes: a condition can\'t depend on another.', $name, $kindGroup->name),
                [] !== $unknown => \sprintf('%s isn\'t a choice of "%s". Its choices: %s.', json_encode(reset($unknown), \JSON_THROW_ON_ERROR), $name, implode(', ', array_map(static fn (string|int $choice): string => json_encode($choice, \JSON_THROW_ON_ERROR), $kind->choices))),
                default => null,
            };
        }

        return null;
    }
}
