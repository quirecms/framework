<?php

declare(strict_types=1);

namespace Quire\Search\Internal;

use Quire\Content\ContentRepository;
use Quire\Content\Permalink\Permalinks;
use Quire\Content\Query\ContentPage;
use Quire\Content\Query\ContentQuery;

/**
 * Searches the published items with pages of their own that the viewer may see, in one group or in all of them ("All": what any group
 * finds, each group narrowed by its own conditions).
 *
 * @internal
 */
final readonly class Searcher
{
    public const int PER_PAGE = 10;

    public function __construct(
        private ContentRepository $content,
        private SearchGroups $groups,
        private Permalinks $permalinks,
    ) {
    }

    public function page(string $terms, ?string $group, int $page): ContentPage
    {
        return $this->query($terms, $group, snippets: true)?->paginate($page, self::PER_PAGE) ?? new ContentPage([], $page, self::PER_PAGE, 0);
    }

    /**
     * @return array<string, int> By group ID, with "all" first
     */
    public function counts(string $terms): array
    {
        $counts = ['all' => $this->query($terms, null)?->count() ?? 0];

        foreach (array_keys($this->groups->all()) as $id) {
            $counts[$id] = 0 === $counts['all'] ? 0 : ($this->query($terms, $id)?->count() ?? 0);
        }

        return $counts;
    }

    private function query(string $terms, ?string $group, bool $snippets = false): ?ContentQuery
    {
        $groups = $this->groups->all();
        $chosen = null === $group ? array_values($groups) : (isset($groups[$group]) ? [$groups[$group]] : []);

        if ([] === $chosen) {
            return null;
        }

        $types = array_values(array_unique(array_merge(...array_map(static fn (array $one): array => $one['types'], $chosen))));
        $query = $this->content->query(...$types)->published()->whereSql(...$this->permalinks->pageCondition())->search($terms, snippets: $snippets);

        if (1 === \count($chosen)) {
            foreach ($chosen[0]['where'] as $field => $value) {
                $query = $query->where($field, $value);
            }

            return $query;
        }

        // Each group's own conditions apply to its own types only: (types of A and A's conditions) or (B's …)
        $parts = [];
        $params = [];

        foreach ($chosen as $one) {
            $narrowed = $this->content->query(...$one['types']);

            foreach ($one['where'] as $field => $value) {
                $narrowed = $narrowed->where($field, $value);
            }

            $sql = [\sprintf('c.type IN (%s)', implode(', ', array_fill(0, \count($one['types']), '?')))];
            array_push($params, ...$one['types']);

            foreach ($narrowed->conditions()['conditions'] as $condition) {
                $sql[] = $condition['sql'];
                array_push($params, ...$condition['params']);
            }

            $parts[] = '('.implode(' AND ', $sql).')';
        }

        return $query->whereSql(implode(' OR ', $parts), $params);
    }
}
