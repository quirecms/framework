<?php

declare(strict_types=1);

namespace Quire\Content\Type;

use Quire\Content\Field\FieldDefinition;

/**
 * A registered kind of content, such as "post", "page" or an extension's "product".
 *
 * @api
 */
final readonly class ContentTypeDefinition
{
    /**
     * The sentences a type may word itself (Extend\ContentType::phrases()): "new" (a button, "New post"),
     * "all" (a link, "All posts"), "count" ("{count, plural, one {# post} other {# posts}}"), "search" (a
     * search box's hint, with {count}) and "empty" ("No posts yet.").
     */
    public const array PHRASES = ['new', 'all', 'count', 'search', 'empty'];

    /** Columns that listings can be sorted by, besides sortable fields. */
    public const array SORT_COLUMNS = ['published_at', 'created_at', 'updated_at', 'title', 'position'];

    /**
     * @param string                         $owner         ID of the extension that registered it, or "core"
     * @param list<string>                   $capabilities  See {@see Capability}; extensions can add their own flags
     * @param string                         $permalink     Default URL pattern, e.g. "/blog/{slug}"
     * @param string                         $sortField     Default sort for listings: a column such as "published_at"
     * @param 'asc'|'desc'                   $sortDirection
     * @param array<string, FieldDefinition> $fields        Keyed by name, in form order
     * @param array<string, string>          $phrases       Of {@see PHRASES}: English ICU messages, translated in the owner's domain
     * @param bool                           $managed       Written only by its owner's code, e.g. a sync: read-only in the admin (see {@see \Quire\Content\ManagedContent})
     * @param bool                           $pages         Whether its items have pages of their own by default; an item can say otherwise (see {@see \Quire\Content\Permalink\Permalinks::hasPage()})
     * @param string|null                    $source        Where a managed type's items come from, e.g. "GitHub", in the owner's domain
     * @param string|null                    $sourceLink    A managed type's string field with each item's address there
     * @param ?class-string                  $urls          The {@see \Quire\Content\Permalink\ContentUrlsInterface} that gives its items' URLs, instead of a permalink pattern; $permalink is "" then
     * @param Versioning|null                $versioning    How its items are versions of one another, for a type that has versions (@experimental)
     * @param array<string, GroupDefinition> $groups        The groups declared for its fields (Extend\ContentType::group()), by name; a field may name a group that isn't declared
     */
    public function __construct(
        public string $id,
        public string $label,
        public string $pluralLabel,
        public string $owner,
        public array $capabilities,
        public string $permalink,
        public string $sortField,
        public string $sortDirection,
        public array $fields = [],
        public array $phrases = [],
        public bool $managed = false,
        public bool $pages = true,
        public ?string $urls = null,
        public ?string $source = null,
        public ?string $sourceLink = null,
        public ?Versioning $versioning = null,
        public array $groups = [],
    ) {
    }

    public function field(string $name): ?FieldDefinition
    {
        return $this->fields[$name] ?? null;
    }

    /**
     * The declared group of this name, if any.
     */
    public function group(string $name): ?GroupDefinition
    {
        return $this->groups[$name] ?? null;
    }

    /**
     * Whether a field applies to an item with these field values: it does unless its group says the item
     * isn't of a kind it applies to (see {@see GroupDefinition::appliesTo()}).
     *
     * @param array<string, mixed> $values The item's fields
     */
    public function applies(FieldDefinition $field, array $values): bool
    {
        $group = null === $field->group ? null : $this->group($field->group);

        return !$group instanceof GroupDefinition || $group->appliesTo($this, $values);
    }

    public function has(string $capability): bool
    {
        return \in_array($capability, $this->capabilities, true);
    }

    /**
     * @internal Compiled into the container as a parameter
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'plural_label' => $this->pluralLabel,
            'owner' => $this->owner,
            'capabilities' => $this->capabilities,
            'permalink' => $this->permalink,
            'sort_field' => $this->sortField,
            'sort_direction' => $this->sortDirection,
            'fields' => array_map(static fn (FieldDefinition $field): array => $field->toArray(), $this->fields),
            'phrases' => $this->phrases,
            'managed' => $this->managed,
            'pages' => $this->pages,
            'urls' => $this->urls,
            'source' => $this->source,
            'source_link' => $this->sourceLink,
            'versioning' => $this->versioning?->toArray(),
            'groups' => array_map(static fn (GroupDefinition $group): array => $group->toArray(), $this->groups),
        ];
    }

    /**
     * @internal
     *
     * @param array<string, mixed> $data As produced by {@see toArray()}
     */
    public static function fromArray(array $data): self
    {
        /** @var array{id: string, label: string, plural_label: string, owner: string, capabilities: list<string>, permalink: string, sort_field: string, sort_direction: 'asc'|'desc', fields?: array<string, array<string, mixed>>, phrases?: array<string, string>, managed?: bool, pages?: bool, urls?: ?class-string, source?: ?string, source_link?: ?string, versioning?: ?array{field: string, of: list<string>, newest: string}, groups?: array<string, array{name: string, owner: string, label?: ?string, only_when?: array<string, list<string|int>>}>} $type */
        $type = $data;

        return new self(
            id: $type['id'],
            label: $type['label'],
            pluralLabel: $type['plural_label'],
            owner: $type['owner'],
            capabilities: $type['capabilities'],
            permalink: $type['permalink'],
            sortField: $type['sort_field'],
            sortDirection: $type['sort_direction'],
            fields: array_map(FieldDefinition::fromArray(...), $type['fields'] ?? []),
            phrases: $type['phrases'] ?? [],
            managed: $type['managed'] ?? false,
            pages: $type['pages'] ?? true,
            urls: $type['urls'] ?? null,
            source: $type['source'] ?? null,
            sourceLink: $type['source_link'] ?? null,
            versioning: isset($type['versioning']) ? Versioning::fromArray($type['versioning']) : null,
            groups: array_map(GroupDefinition::fromArray(...), $type['groups'] ?? []),
        );
    }
}
