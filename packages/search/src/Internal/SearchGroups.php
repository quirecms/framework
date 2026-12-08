<?php

declare(strict_types=1);

namespace Quire\Search\Internal;

use Quire\Content\Type\Capability;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Search\Extend\Search;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;

/**
 * The search page's groups: the site's own ({@see Search}), each keeping only its searchable types, or one
 * per searchable type.
 *
 * @internal
 */
final readonly class SearchGroups
{
    public function __construct(
        private ContentTypeRegistry $types,
        private ContainerBagInterface $parameters,
    ) {
    }

    /**
     * @return array<string, array{id: string, label: string, types: non-empty-list<string>, where: array<string, scalar|null>}> By ID, in order
     */
    public function all(): array
    {
        $searchable = array_keys($this->types->withCapability(Capability::SEARCHABLE));
        $groups = [];

        foreach ($this->declared() as $group) {
            $types = array_values(array_intersect($group['types'], $searchable));

            if ([] !== $types) {
                $groups[$group['id']] = ['id' => $group['id'], 'label' => $group['label'], 'types' => $types, 'where' => $group['where']];
            }
        }

        if ([] === $this->declared()) {
            foreach ($searchable as $type) {
                $groups[$type] = ['id' => $type, 'label' => $this->types->get($type)->pluralLabel, 'types' => [$type], 'where' => []];
            }
        }

        return $groups;
    }

    /**
     * Declared groups naming types that don't exist or aren't searchable, for the site report.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];

        foreach ($this->declared() as $group) {
            foreach ($group['types'] as $type) {
                if (!$this->types->has($type)) {
                    $problems[] = \sprintf('The search group "%s" names the content type "%s", which the site doesn\'t have.', $group['id'], $type);
                } elseif (!$this->types->get($type)->has(Capability::SEARCHABLE)) {
                    $problems[] = \sprintf('The search group "%s" names the content type "%s", which isn\'t searchable: add the "searchable" capability to it, or take it out of the group.', $group['id'], $type);
                }
            }
        }

        return $problems;
    }

    /**
     * @return list<array{id: string, label: string, types: list<string>, where: array<string, scalar|null>}>
     */
    private function declared(): array
    {
        /** @var list<array{id: string, label: string, types: list<string>, where: array<string, scalar|null>}> $declared Absent when no extension declares groups */
        $declared = $this->parameters->all()[Search::PARAMETER] ?? [];

        return $declared;
    }
}
