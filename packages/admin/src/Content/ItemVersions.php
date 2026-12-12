<?php

declare(strict_types=1);

namespace Quire\Admin\Content;

use Quire\Content\Content;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Field\FieldStorage;
use Quire\Content\Field\Type\RelationField;
use Quire\Content\Query\ContentQuery;
use Quire\Content\Type\ContentTypeDefinition;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Content\Type\Versioning;

/**
 * The items of a type with versions ({@see Versioning}) as the admin shows them: one for each thing in a
 * search, and an item's other versions on its page. Only what the current user may see in the type's list.
 *
 * An item whose relation to the thing is missing (e.g. its product was deleted) stands alone: without it,
 * nothing says what it's a version of.
 *
 * @internal
 */
final readonly class ItemVersions
{
    /** The older versions a search reads at a time, to find things whose newest version doesn't match */
    public const int OLDER_READ = 50;

    /** The versions an item's page lists, the last published first */
    public const int LISTED = 50;

    public function __construct(
        private ContentLists $lists,
        private ContentTypeRegistry $types,
    ) {
    }

    /**
     * The things that match the words, each as one item: its newest version, or when that one doesn't match,
     * the last published of those that do.
     *
     * @return list<Content> At most $limit
     */
    public function search(ContentTypeDefinition $type, Versioning $versioning, string $words, int $limit): array
    {
        $matches = fn (): ContentQuery => $this->lists->query($type)->search($words, prefix: true);
        // More than needed, in case an extension marks several versions of one thing as the newest
        $found = $this->grouped($type, $versioning, $matches()->where('fields.'.$versioning->newest, '=', true)->limit(2 * $limit)->get());

        // The things found are left out of each read, so one with a long history never hides another: a read
        // finds at least one more thing, or it's the last
        while (\count($found) < $limit) {
            $query = $matches()->whereSql('(c.fields->>?) IS DISTINCT FROM \'true\'', [$versioning->newest]);

            foreach ($found as $item) {
                $query = $this->without($query, $type, $versioning, $item);
            }

            $older = $query->limit(self::OLDER_READ)->get();
            $more = array_diff_key($this->grouped($type, $versioning, $older), $found);
            $found += $more;

            if ([] === $more || \count($older) < self::OLDER_READ) {
                break;
            }
        }

        return \array_slice(array_values($found), 0, $limit);
    }

    /**
     * What tells each item apart, beside its title: the thing it belongs to, if the user may see it, and its
     * version. Items that would still read the same also get the other fields that make them different things.
     *
     * @param list<Content> $items
     *
     * @return array<string, list<string>> By item ID
     */
    public function details(ContentTypeDefinition $type, Versioning $versioning, array $items): array
    {
        $relation = array_find($this->fields($type, $versioning), static fn (FieldDefinition $field): bool => FieldStorage::Relation === $field->storage());
        $titles = $relation instanceof FieldDefinition ? $this->titles($relation, $items) : [];
        $details = $same = [];

        foreach ($items as $item) {
            $thing = $relation instanceof FieldDefinition ? $titles[self::text($item->field($relation->name))] ?? '' : '';
            $details[$item->id] = array_values(array_filter([$thing, $this->version($versioning, $item)], static fn (string $text): bool => '' !== $text));
            $same[json_encode([$item->title, $details[$item->id]], \JSON_THROW_ON_ERROR)][] = $item;
        }

        foreach (array_filter($same, static fn (array $alike): bool => \count($alike) > 1) as $alike) {
            foreach ($alike as $item) {
                foreach ($this->fields($type, $versioning) as $field) {
                    $text = FieldStorage::Relation === $field->storage() ? '' : self::text($item->field($field->name));

                    if ('' !== $text) {
                        $details[$item->id][] = $text;
                    }
                }
            }
        }

        return $details;
    }

    /**
     * Every version of the item's thing, the item itself too, the last published first.
     *
     * @return array{versions: list<array{item: Content, version: string}>, more: bool} No versions when it's the only one
     */
    public function of(ContentTypeDefinition $type, Content $item): array
    {
        $none = ['versions' => [], 'more' => false];
        $versioning = $type->versioning;

        if (!$versioning instanceof Versioning || null === $this->key($type, $versioning, $item)) {
            return $none;
        }

        $query = $this->lists->query($type);

        foreach ($this->fields($type, $versioning) as $field) {
            $value = $item->field($field->name);
            $query = '' === self::text($value)
                ? $query->whereSql('COALESCE(c.fields->>?, \'\') = \'\'', [$field->name])
                : $query->where('fields.'.$field->name, '=', $value);
        }

        $versions = $query->orderBy('published_at', 'desc')->limit(self::LISTED + 1)->get();

        if (\count($versions) < 2) {
            return $none;
        }

        return [
            'versions' => array_map(fn (Content $version): array => ['item' => $version, 'version' => '' === ($number = $this->version($versioning, $version)) ? $version->title : $number], \array_slice($versions, 0, self::LISTED)),
            'more' => \count($versions) > self::LISTED,
        ];
    }

    /**
     * The query without any version of the item's thing; without the item alone when it's a version of nothing.
     */
    private function without(ContentQuery $query, ContentTypeDefinition $type, Versioning $versioning, Content $item): ContentQuery
    {
        if (null === $this->key($type, $versioning, $item)) {
            return $query->where('id', '!=', $item->id);
        }

        $same = $params = [];

        foreach ($this->fields($type, $versioning) as $field) {
            $same[] = 'COALESCE(c.fields->>?, \'\') = ?';
            $params[] = $field->name;
            $params[] = self::text($item->field($field->name));
        }

        return $query->whereSql('NOT ('.implode(' AND ', $same).')', $params);
    }

    /**
     * One item for each thing, in the order they were found: the last published, ties by ID.
     *
     * @param list<Content> $items
     *
     * @return array<string, Content>
     */
    private function grouped(ContentTypeDefinition $type, Versioning $versioning, array $items): array
    {
        $found = [];

        foreach ($items as $item) {
            $key = $this->key($type, $versioning, $item) ?? $item->id;
            $kept = $found[$key] ?? null;

            if (!$kept instanceof Content || [$item->publishedAt, $item->id] > [$kept->publishedAt, $kept->id]) {
                $found[$key] = $item;
            }
        }

        return $found;
    }

    /**
     * The same for every version of one thing; null for an item whose relation to it is missing. A field
     * without a value equals one with an empty text.
     */
    private function key(ContentTypeDefinition $type, Versioning $versioning, Content $item): ?string
    {
        $values = [];

        foreach ($this->fields($type, $versioning) as $field) {
            $value = self::text($item->field($field->name));

            if ('' === $value && FieldStorage::Relation === $field->storage()) {
                return null;
            }

            $values[] = $value;
        }

        return json_encode($values, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<FieldDefinition>
     */
    private function fields(ContentTypeDefinition $type, Versioning $versioning): array
    {
        return array_values(array_filter(array_map($type->field(...), $versioning->of)));
    }

    /**
     * The titles of the items linked to, of those the user may see in the admin.
     *
     * @param list<Content> $items
     *
     * @return array<string, string> By ID
     */
    private function titles(FieldDefinition $relation, array $items): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (Content $item): string => self::text($item->field($relation->name)), $items), static fn (string $id): bool => '' !== $id)));
        $titles = [];

        if ([] === $ids) {
            return [];
        }

        foreach (RelationField::targetTypes($relation) as $target) {
            if ($this->types->has($target) && $this->lists->canList($this->types->get($target))) {
                foreach ($this->lists->query($this->types->get($target))->where('id', 'in', $ids)->limit(\count($ids))->get() as $linked) {
                    $titles[$linked->id] = $linked->title;
                }
            }
        }

        return $titles;
    }

    /**
     * "v1.2.0" for "1.2.0"; any other version as it is, e.g. "v1.2.0" or "next".
     */
    private function version(Versioning $versioning, Content $item): string
    {
        $version = trim(self::text($item->field($versioning->field)));

        return 1 === preg_match('/^\d/', $version) ? 'v'.$version : $version;
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            \is_bool($value) => $value ? 'true' : 'false',
            \is_scalar($value) => (string) $value,
            default => '',
        };
    }
}
