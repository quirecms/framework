<?php

declare(strict_types=1);

namespace Quire\Search\Extend;

use Quire\Extend\ExtenderContext;
use Quire\Extend\ExtenderInterface;

/**
 * The kinds of results the search page filters by, e.g. "Docs" and "Research":
 *
 *     new Search()
 *         ->group('docs', 'Docs', types: ['doc'], where: ['fields.latest' => true])
 *         ->group('research', 'Research', types: ['paper', 'case_study']),
 *
 * A group finds its types' items, narrowed by `where` (fields declared filterable, compared for
 * equality), and "All" finds what any group does. Only searchable types are searched (the content
 * type's "searchable" capability). Without groups, each searchable type is its own.
 *
 * @api
 *
 * @experimental Until a second site declares groups
 */
final class Search implements ExtenderInterface
{
    /** @internal Parameter: list<array{id: string, label: string, types: list<string>, where: array<string, scalar|null>, owner: string}> */
    public const string PARAMETER = 'quire_search.groups';

    public const int MAX_GROUPS = 8;

    private const string ID = '/^[a-z][a-z0-9_-]{0,31}$/D';

    private const string FIELD = '/^(fields\.[a-z][a-z0-9_]{0,63}|locale)$/D';

    /** @var list<array{id: string, label: string, types: array<mixed>, where: array<mixed>}> Checked in {@see extend()}: a site's code may pass anything */
    private array $groups = [];

    /**
     * @param list<string>               $types Content type IDs
     * @param array<string, scalar|null> $where Field => value, e.g. ['fields.latest' => true]
     *
     * @phpstan-param array<mixed> $types
     * @phpstan-param array<mixed> $where
     */
    public function group(string $id, string $label, array $types, array $where = []): self
    {
        $this->groups[] = ['id' => $id, 'label' => $label, 'types' => $types, 'where' => $where];

        return $this;
    }

    public function extend(ExtenderContext $context): void
    {
        /** @var list<array{id: string, owner: string}> $registered */
        $registered = $context->container()->getParameterBag()->all()[self::PARAMETER] ?? [];

        if (\count($registered) + \count($this->groups) > self::MAX_GROUPS) {
            throw $context->error('Search\Extend\Search', \sprintf('A site has at most %d search groups.', self::MAX_GROUPS));
        }

        foreach ($this->groups as $group) {
            $where = \sprintf('Search\Extend\Search->group("%s")', $group['id']);
            $taken = array_first(array_filter($registered, static fn (array $other): bool => $other['id'] === $group['id'])) ?? null;

            $problem = match (true) {
                null !== $taken => \sprintf('A search group with this ID is already declared by "%s".', $taken['owner']),
                'all' === $group['id'] || 1 !== preg_match(self::ID, $group['id']) => 'A search group\'s ID starts with a lowercase letter, then up to 31 lowercase letters, digits, "_" or "-", and isn\'t "all".',
                '' === trim($group['label']) => 'A search group needs a label.',
                [] === $group['types'] || [] !== array_filter($group['types'], static fn (mixed $type): bool => !\is_string($type) || '' === $type) => 'A search group names one or more content types.',
                [] !== array_filter(array_keys($group['where']), static fn (int|string $field): bool => !\is_string($field) || 1 !== preg_match(self::FIELD, $field)) => 'A search group filters by "fields.<name>" or "locale".',
                [] !== array_filter($group['where'], static fn (mixed $value): bool => null !== $value && !\is_scalar($value)) => 'A search group compares fields with a string, number, true, false or null.',
                default => null,
            };

            if (null !== $problem) {
                throw $context->error($where, $problem);
            }

            $context->appendToParameter(self::PARAMETER, [...$group, 'types' => array_values($group['types']), 'owner' => $context->id]);
            $registered[] = ['id' => $group['id'], 'owner' => $context->id];
        }
    }
}
