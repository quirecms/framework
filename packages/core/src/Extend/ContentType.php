<?php

declare(strict_types=1);

namespace Quire\Extend;

use Quire\Content\Field\FieldDefinition;
use Quire\Content\Field\FieldStorage;
use Quire\Content\Field\FieldType;
use Quire\Content\Field\FieldTypeInstances;
use Quire\Content\Field\FieldTypeInterface;
use Quire\Content\Field\HoldsStorageObjectsInterface;
use Quire\Content\Field\Type\RelationField;
use Quire\Content\Permalink\ContentUrlsInterface;
use Quire\Content\Permalink\PermalinkPattern;
use Quire\Content\Type\Capability;
use Quire\Content\Type\ContentTypeDefinition;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Content\Type\GroupDefinition;
use Quire\Content\Type\Versioning;
use Quire\Schema\SchemaIds;

/**
 * Registers a content type, or adds capabilities and fields to one that another extension registered.
 *
 *     new Extend\ContentType('product')
 *         ->label('Product', 'Products')
 *         ->capabilities(Capability::REVISIONS, Capability::LISTABLE, Capability::SEARCHABLE)
 *         ->field('price', 'float', required: true, min: 0, sortable: true)
 *         ->field('color', 'enum', choices: ['red', 'blue'], filterable: true)
 *         ->permalink('/products/{slug}')
 *         ->sortBy('title');
 *
 *     Extend\ContentType::existing('post')
 *         ->addCapabilities('commentable')
 *         ->field('subtitle', 'string', maxLength: 200);
 *
 * A type whose items are content but not pages, e.g. the people named as authors, is `->pages(false)`:
 * they're read through relations and queries, and have no URL, sitemap entry, feed entry or search
 * result of their own. An item can still be given its page, and an item of another type can do without.
 *
 * A type whose items an extension's own code writes, e.g. synced from elsewhere, is `->managed()`: the
 * admin shows its items without letting anyone change them, and core refuses writes outside
 * {@see \Quire\Content\ManagedContent::write()}.
 *
 * Read the registered types with {@see ContentTypeRegistry}.
 *
 * @api
 */
final class ContentType implements ExtenderInterface
{
    /** @internal Parameter: list<{owner, by, type, contentType, field}>, fields of another extension's type */
    public const string FIELD_TYPE_USES_PARAMETER = 'quire.content.field_type_uses';

    /** Tags the {@see ContentUrlsInterface} services, with the type they serve as "type". */
    public const string URLS_TAG = 'quire.content.urls';

    private const string ID_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    private const string CAPABILITY_PATTERN = '/^[a-z][a-z0-9_]*$/';

    private const string FIELD_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    /** B-tree index entries must stay well below PostgreSQL's limit of about 2700 bytes. */
    private const int MAX_INDEXED_LENGTH = 1000;

    private const int DEFAULT_INDEXED_LENGTH = 255;

    private ?string $label = null;

    private ?string $pluralLabel = null;

    /** @var array<string, string>|null */
    private ?array $phrases = null;

    /** @var list<string>|null */
    private ?array $capabilities = null;

    /** @var list<string> */
    private array $addedCapabilities = [];

    private ?string $permalink = null;

    private ?string $sortField = null;

    private string $sortDirection = 'asc';

    private bool $managed = false;

    private ?string $source = null;

    private ?string $sourceLink = null;

    private ?Versioning $versioning = null;

    private bool $pages = true;

    /** @var ?class-string */
    private ?string $urls = null;

    /** @var list<array<string, mixed>> */
    private array $fields = [];

    /** @var array<string, list<string>> Former names of fields, by field */
    private array $formerly = [];

    /** @var array<string, array{label: ?string, onlyWhen: array<mixed>}> Groups declared here, by name */
    private array $groups = [];

    public function __construct(
        private readonly string $id,
        private readonly bool $existing = false,
    ) {
    }

    /**
     * Changes a type registered by core or by another extension. Only capabilities and fields can be added.
     */
    public static function existing(string $id): self
    {
        return new self($id, existing: true);
    }

    /**
     * Names shown in admin interfaces. Defaults to the ID, e.g. "Product" and "Products".
     */
    public function label(string $singular, ?string $plural = null): self
    {
        $this->label = $singular;
        $this->pluralLabel = $plural;

        return $this;
    }

    /**
     * The sentences that name the type, in English ICU MessageFormat, so each language can word them whole
     * rather than drop a noun into a sentence ("New post" is "Neuer Beitrag", "New page" is "Neue Seite").
     * Translations go in the extension's domain, keyed by these texts. Any left out reads "New: Recipe",
     * "Recipes: 4" and so on.
     *
     *     ->phrases([
     *         'new' => 'New recipe',
     *         'all' => 'All recipes',
     *         'count' => '{count, plural, one {# recipe} other {# recipes}}',
     *         'search' => 'Search {count, plural, one {# recipe} other {# recipes}}…',
     *         'empty' => 'No recipes yet.',
     *     ])
     *
     * @param array<string, string> $phrases Of {@see ContentTypeDefinition::PHRASES}
     */
    public function phrases(array $phrases): self
    {
        $this->phrases = $phrases;

        return $this;
    }

    /**
     * Replaces the type's capabilities. See {@see Capability} for those core understands.
     */
    public function capabilities(string ...$capabilities): self
    {
        $this->capabilities = array_values($capabilities);

        return $this;
    }

    public function addCapabilities(string ...$capabilities): self
    {
        $this->addedCapabilities = [...$this->addedCapabilities, ...array_values($capabilities)];

        return $this;
    }

    /**
     * Declares a typed field, stored in the item's "fields" and checked on every save.
     *
     * @param FieldType|string     $type       "string", "text", "int", "float", "bool", "enum", "list", "date", "datetime", "json",
     *                                         or a type an extension adds with Extend\FieldTypes
     * @param mixed                $default    Set on new items that don't provide a value
     * @param bool                 $required   New items must have a value, and it can't be removed
     * @param list<string|int>     $choices    Allowed values, for "enum" fields
     * @param int|float|null       $min        Smallest value, for "int" and "float" fields
     * @param int|float|null       $max        Largest value, for "int" and "float" fields
     * @param int|null             $maxLength  Most characters, for "string", "text" and "list" fields (per item). Indexed
     *                                         string fields default to 255 and allow at most 1000.
     * @param bool                 $sortable   Listings can sort by it. The field gets a database index.
     * @param bool                 $filterable Listings can filter by it. The field gets a database index.
     * @param string|null          $widget     Hint for admin interfaces, e.g. "textarea" or "color"
     * @param int|null             $order      Position in admin forms; defaults to declaration order
     * @param array<string, mixed> $options    The type's own options, for types of extensions
     * @param string|null          $id         Its stable ID (a UUID), to keep a field exported from the admin as the same field; by default one made from the type's and the field's names
     * @param bool|string          $withheld   For a field that holds files: they aren't served to those who may not edit the item, always (true)
     *                                         or when the item's bool field of this name is on. They're then unavailable unless an extension
     *                                         delivers them its own way, e.g. quire/forms mailing a link (@experimental)
     */
    public function field(
        string $name,
        FieldType|string $type,
        mixed $default = null,
        bool $required = false,
        array $choices = [],
        int|float|null $min = null,
        int|float|null $max = null,
        ?int $maxLength = null,
        bool $sortable = false,
        bool $filterable = false,
        ?string $label = null,
        ?string $help = null,
        ?string $group = null,
        ?string $widget = null,
        ?int $order = null,
        array $options = [],
        ?string $id = null,
        bool|string $withheld = false,
    ): self {
        $this->fields[] = ['name' => $name, 'type' => $type, 'default' => $default, 'required' => $required, 'choices' => $choices, 'min' => $min, 'max' => $max, 'maxLength' => $maxLength, 'sortable' => $sortable, 'filterable' => $filterable, 'label' => $label, 'help' => $help, 'group' => $group, 'widget' => $widget, 'order' => $order, 'options' => $options, 'id' => $id, 'withheld' => $withheld];

        return $this;
    }

    /**
     * Declares a group of the type's fields (those declared with the same "group:"): its label, and the
     * kinds of item it applies to, e.g. group("Paper", onlyWhen: ["kind" => ["Paper"]]). Admin forms show
     * a group with a condition only for items of those kinds. Its values are kept, checked and returned
     * whatever the item's kind; a required field of a group that doesn't apply isn't required of the item.
     * An item whose kind is empty gets no group with a condition: make the kind field required to always
     * have one.
     *
     * The condition names one enum field of the type (declared here, or by another extension) and a list
     * of its choices; that field can't itself be in a group with a condition. Every declared group must be
     * used by a field. Declarations in code only: groups made in the admin's schema have no conditions.
     *
     * @param string|null                     $label    Its label in admin forms; defaults to its name
     * @param array<string, list<string|int>> $onlyWhen The enum field, and the choices the group applies to
     */
    public function group(string $name, ?string $label = null, array $onlyWhen = []): self
    {
        $this->groups[$name] = ['label' => $label, 'onlyWhen' => $onlyWhen];

        return $this;
    }

    /**
     * Names a field had before, while a change made in the admin moves its values to its new name.
     *
     * @internal For the admin's schema layer: code renames come with the comparison of code changes
     *
     * @param list<string> $names
     */
    public function formerly(string $field, array $names): self
    {
        $this->formerly[$field] = $names;

        return $this;
    }

    /**
     * Default URL pattern, built from static text and the placeholders {slug}, {path} (ancestors' slugs
     * and the item's, for hierarchical types), {id}, {year}, {month} and {day}. Sites can change it.
     *
     * Defaults to "/{type}/{slug}", or "/{type}/{path}" for hierarchical types.
     */
    public function permalink(string $pattern): self
    {
        $this->permalink = $pattern;

        return $this;
    }

    /**
     * Default order of listings: "published_at", "created_at", "updated_at", "title", "position", or a
     * sortable field as "fields.<name>".
     *
     * Defaults to "position" ascending for hierarchical types and "published_at" descending otherwise.
     *
     * @param 'asc'|'desc' $direction
     */
    public function sortBy(string $field, string $direction = 'asc'): self
    {
        $this->sortField = $field;
        $this->sortDirection = $direction;

        return $this;
    }

    /**
     * Items are written only by the registering extension's code, through
     * {@see \Quire\Content\ManagedContent::write()}: e.g. docs synced from a repository. The admin shows them,
     * and nobody can change them there, admins included: it shows them read-only, saying where they come
     * from and linking there.
     *
     *     ->field('html_url', 'string')->managed(source: 'GitHub', link: 'html_url')
     *
     * @experimental Until a second extension manages a type
     *
     * @param string|null $source Where the items come from, e.g. "GitHub", translated in the extension's domain
     * @param string|null $link   A string field of the type with each item's address there; only http(s) addresses are linked
     */
    public function managed(?string $source = null, ?string $link = null): self
    {
        $this->managed = true;
        $this->source = $source;
        $this->sourceLink = $link;

        return $this;
    }

    /**
     * Whether items have pages of their own: true by default. With false, an item has a page only if it's
     * given one (the item's "Has its own page" setting), and the type can't be listable, since its list
     * would link nowhere. Changing it later changes every item that follows the type's default.
     */
    public function pages(bool $pages = true): self
    {
        $this->pages = $pages;

        return $this;
    }

    /**
     * The items' URLs come from the given {@see ContentUrlsInterface} instead of a permalink pattern, and the
     * extension's own routes serve them: for URLs a pattern can't express, e.g. docs by product and version.
     * Sites then can't change the URLs in settings, and the type isn't listable: its lists are the extension's
     * pages.
     *
     * @experimental Until a second extension uses it
     *
     * @param class-string<ContentUrlsInterface> $class
     */
    public function urls(string $class): self
    {
        $this->urls = $class;

        return $this;
    }

    /**
     * Items are versions of one another, e.g. a doc of each release: those whose "of" fields are equal. The
     * admin's search then shows each thing once, as its newest version, and an item's page links its others.
     *
     *     ->field('product', 'relation', options: ['types' => ['product'], 'multiple' => false])
     *     ->field('path', 'string', filterable: true)
     *     ->field('version', 'string')
     *     ->field('latest', 'bool', filterable: true)
     *     ->versionedBy('version', of: ['product', 'path'], newest: 'latest')
     *
     * @experimental Until a second extension uses it
     *
     * @param string       $field  The string field with an item's version
     * @param list<string> $of     What it's a version of: filterable fields, and relations to one item. An
     *                             item whose relation is missing isn't a version of anything
     * @param string       $newest A filterable bool field your code keeps on for the newest version: which one
     *                             that is, is yours to say ("0.10.0" sorts before "0.9.0" as text). Without
     *                             one that's on, the last published counts
     */
    public function versionedBy(string $field, array $of, string $newest): self
    {
        $this->versioning = new Versioning($field, $of, $newest);

        return $this;
    }

    public function extend(ExtenderContext $context): void
    {
        $container = $context->container();
        $all = $container->getParameterBag()->all()[ContentTypeRegistry::PARAMETER] ?? [];
        $all = \is_array($all) ? $all : [];

        $type = $this->existing ? $this->modified($context, $all) : $this->registered($context, $all);
        $type = $this->withFields($context, $type);
        $type = $this->withGroups($context, $type);

        if (!$this->existing) {
            $this->validateSort($context, $type);
            $this->validateVersioning($context, $type);
        }

        $all[$this->id] = $type->toArray();
        $container->setParameter(ContentTypeRegistry::PARAMETER, $all);
    }

    /**
     * @param array<mixed> $all
     */
    private function registered(ExtenderContext $context, array $all): ContentTypeDefinition
    {
        $where = \sprintf('Extend\ContentType("%s")', $this->id);

        if (1 !== preg_match(self::ID_PATTERN, $this->id)) {
            throw $context->error($where, 'Type IDs start with a lowercase letter, followed by up to 63 lowercase letters, digits or underscores, e.g. "product".');
        }

        $existing = $all[$this->id] ?? null;

        if (\is_array($existing)) {
            $owner = \is_string($existing['owner'] ?? null) ? $existing['owner'] : 'another extension';

            throw $context->error($where, \sprintf('The type is already registered by "%s". To add capabilities to it, use Extend\ContentType::existing("%s").', $owner, $this->id));
        }

        $capabilities = $this->validCapabilities($context, $where, [...$this->capabilities ?? [], ...$this->addedCapabilities]);
        $hierarchical = \in_array(Capability::HIERARCHICAL, $capabilities, true);
        $this->validatePages($context, $where, $this->pages, $capabilities);
        if (null !== $this->urls) {
            $error = match (true) {
                null !== $this->permalink => 'A type has a permalink pattern or URLs from its extension (urls()), not both.',
                !class_exists($this->urls) || !is_a($this->urls, ContentUrlsInterface::class, true) => \sprintf('urls() takes a class implementing %s.', ContentUrlsInterface::class),
                \in_array(Capability::LISTABLE, $capabilities, true) => 'A type whose extension gives its URLs (urls()) isn\'t listable: its lists are the extension\'s own pages. Leave out Capability::LISTABLE.',
                default => null,
            };
            if (null !== $error) {
                throw $context->error($where, $error);
            }
            $context->service($this->urls)->addTag(self::URLS_TAG, ['type' => $this->id]);
            $permalink = '';
        } else {
            $permalink = $this->permalink ?? \sprintf('/%s/{%s}', str_replace('_', '-', $this->id), $hierarchical ? 'path' : 'slug');
            $this->validatePermalink($context, $where, $permalink, $hierarchical);
        }

        $sortField = $this->sortField ?? ($hierarchical ? 'position' : 'published_at');
        $sortDirection = null === $this->sortField && !$hierarchical ? 'desc' : $this->sortDirection;

        if ('asc' !== $sortDirection && 'desc' !== $sortDirection) {
            throw $context->error($where, 'The sort direction is "asc" or "desc".');
        }

        $label = $this->label ?? ucfirst(str_replace('_', ' ', $this->id));
        $phrases = $this->phrases ?? [];

        foreach ($phrases as $name => $phrase) {
            if (!\in_array($name, ContentTypeDefinition::PHRASES, true)) {
                throw $context->error(\sprintf('Extend\ContentType("%s")::phrases()', $this->id), \sprintf('"%s" isn\'t a phrase a type words. Phrases: %s.', $name, implode(', ', ContentTypeDefinition::PHRASES)));
            }

            if ('' === trim($phrase)) {
                throw $context->error(\sprintf('Extend\ContentType("%s")::phrases()', $this->id), \sprintf('The phrase "%s" is empty.', $name));
            }

            try {
                new \MessageFormatter('en', $phrase);
            } catch (\IntlException) {
                throw $context->error(\sprintf('Extend\ContentType("%s")::phrases()', $this->id), \sprintf('The phrase "%s" isn\'t an ICU message (%s). A brace meant as text is quoted: "\'{\'".', $name, intl_get_error_message()));
            }

            if ('count' === $name && !str_contains($phrase, '{count')) {
                throw $context->error(\sprintf('Extend\ContentType("%s")::phrases()', $this->id), 'The phrase "count" says how many with {count}, e.g. "{count, plural, one {# recipe} other {# recipes}}".');
            }
        }

        return new ContentTypeDefinition(
            id: $this->id,
            label: $label,
            pluralLabel: $this->pluralLabel ?? $label.'s',
            owner: $context->id,
            capabilities: $capabilities,
            permalink: $permalink,
            sortField: $sortField,
            sortDirection: $sortDirection,
            phrases: $phrases,
            managed: $this->managed,
            pages: $this->pages,
            urls: $this->urls,
            source: $this->source,
            sourceLink: $this->sourceLink,
            versioning: $this->versioning,
        );
    }

    /**
     * @param array<mixed> $all
     */
    private function modified(ExtenderContext $context, array $all): ContentTypeDefinition
    {
        $where = \sprintf('Extend\ContentType::existing("%s")', $this->id);
        $existing = $all[$this->id] ?? null;

        if (!\is_array($existing)) {
            throw $context->error($where, 'No content type with this ID is registered yet. If another extension provides it, require that extension in composer.json, so it boots first.');
        }

        if (null !== $this->label || null !== $this->phrases || null !== $this->capabilities || null !== $this->permalink || null !== $this->sortField || !$this->pages || null !== $this->urls) {
            throw $context->error($where, 'Only capabilities and fields can be added to a type registered elsewhere. Sites change permalinks in settings.');
        }

        /** @var array<string, mixed> $existing */
        $type = ContentTypeDefinition::fromArray($existing);
        $capabilities = $this->validCapabilities($context, $where, [...$type->capabilities, ...$this->addedCapabilities]);

        if (\in_array(Capability::HIERARCHICAL, $capabilities, true) && !$type->has(Capability::HIERARCHICAL)) {
            throw $context->error($where, 'Only the extension that registers a type can make it hierarchical.');
        }

        if ($this->managed) {
            throw $context->error($where, 'Only the extension that registers a type can make it managed.');
        }

        if ($this->versioning instanceof Versioning) {
            throw $context->error($where, 'Only the extension that registers a type can say how its items are versions of one another.');
        }

        $this->validatePages($context, $where, $type->pages, $capabilities);

        if (null !== $type->urls && \in_array(Capability::LISTABLE, $capabilities, true)) {
            throw $context->error($where, 'Its extension gives its URLs (urls()), so it isn\'t listable: its lists are that extension\'s own pages.');
        }

        if ($type->managed && [] !== $this->fields) {
            throw $context->error($where, \sprintf('"%s" manages this type: only its code writes the items, so fields added elsewhere could never be filled.', $type->owner));
        }

        return new ContentTypeDefinition(
            id: $type->id,
            label: $type->label,
            pluralLabel: $type->pluralLabel,
            owner: $type->owner,
            capabilities: $capabilities,
            permalink: $type->permalink,
            sortField: $type->sortField,
            sortDirection: $type->sortDirection,
            fields: $type->fields,
            phrases: $type->phrases,
            managed: $type->managed,
            pages: $type->pages,
            urls: $type->urls,
            source: $type->source,
            sourceLink: $type->sourceLink,
            versioning: $type->versioning,
            groups: $type->groups,
        );
    }

    /**
     * @param list<string> $capabilities
     */
    private function validatePages(ExtenderContext $context, string $where, bool $pages, array $capabilities): void
    {
        if (!$pages && \in_array(Capability::LISTABLE, $capabilities, true)) {
            throw $context->error($where, 'A type without pages can\'t be listable: its list would link to items that have no page. Leave out Capability::LISTABLE, or give the type pages.');
        }
    }

    private function validateSort(ExtenderContext $context, ContentTypeDefinition $type): void
    {
        $where = \sprintf('Extend\ContentType("%s")::sortBy()', $this->id);

        if (str_starts_with($type->sortField, 'fields.')) {
            $field = $type->field(substr($type->sortField, \strlen('fields.')));

            if (!$field instanceof FieldDefinition || !$field->sortable) {
                throw $context->error($where, \sprintf('Listings can only be sorted by fields declared with "sortable: true", which "%s" isn\'t.', $type->sortField));
            }
        } elseif (!\in_array($type->sortField, ContentTypeDefinition::SORT_COLUMNS, true)) {
            throw $context->error($where, \sprintf('Listings can\'t be sorted by "%s". Use one of: %s, or a sortable field as "fields.<name>".', $type->sortField, implode(', ', ContentTypeDefinition::SORT_COLUMNS)));
        }
    }

    private function validateVersioning(ExtenderContext $context, ContentTypeDefinition $type): void
    {
        $versioning = $type->versioning;

        if (!$versioning instanceof Versioning) {
            return;
        }

        $newest = $type->field($versioning->newest);
        $error = match (true) {
            FieldType::String->value !== $type->field($versioning->field)?->type => \sprintf('"%s" isn\'t a string field of the type: the version is read from one.', $versioning->field),
            FieldType::Bool->value !== $newest?->type || !$newest->filterable => \sprintf('"%s" isn\'t a bool field of the type declared with "filterable: true": it says which version is the newest.', $versioning->newest),
            [] === $versioning->of => '"of" names the fields that are equal in versions of the same thing, e.g. ["product", "path"].',
            \count($versioning->of) !== \count(array_unique($versioning->of)) || [] !== array_intersect($versioning->of, [$versioning->field, $versioning->newest]) => '"of" names each field once, and neither the version nor the newest one\'s.',
            default => null,
        };

        foreach (null === $error ? $versioning->of : [] as $name) {
            $field = $type->field($name);
            $error ??= match (true) {
                !$field instanceof FieldDefinition => \sprintf('"%s" in "of" isn\'t a field of the type.', $name),
                FieldStorage::Relation === $field->storage() => RelationField::isMultiple($field) ? \sprintf('"%s" in "of" links to several items: a version is of one thing. Declare the relation with "multiple" => false.', $name) : null,
                FieldStorage::TextList === $field->storage() => \sprintf('"%s" in "of" is a list: a version is of one thing.', $name),
                !$field->isIndexed() => \sprintf('"%s" in "of" needs "filterable: true", so an item\'s other versions are found.', $name),
                default => null,
            };
        }

        if (null !== $error) {
            throw $context->error(\sprintf('Extend\ContentType("%s")::versionedBy()', $this->id), $error);
        }
    }

    private function withFields(ExtenderContext $context, ContentTypeDefinition $type): ContentTypeDefinition
    {
        $fields = $type->fields;
        $nextOrder = [] === $fields ? 0 : max(array_map(static fn (FieldDefinition $field): int => $field->order, $fields)) + 10;

        foreach ($this->fields as $declaration) {
            $field = $this->fieldDefinition($context, $declaration, $nextOrder);

            if (isset($fields[$field->name])) {
                throw $context->error(\sprintf('Extend\ContentType("%s")::field("%s")', $this->id, $field->name), \sprintf('The field is already declared by "%s".', $fields[$field->name]->owner));
            }

            foreach ($fields as $other) {
                if ([] !== $taken = array_intersect($field->names(), $other->names())) {
                    throw $context->error(\sprintf('Extend\ContentType("%s")::field("%s")', $this->id, $field->name), \sprintf('The name "%s" is the field "%s"\'s, now or before.', reset($taken), $other->name));
                }

                if ($other->id === $field->id) {
                    throw $context->error(\sprintf('Extend\ContentType("%s")::field("%s")', $this->id, $field->name), \sprintf('The field "%s" (of "%s") already has the ID %s.', $other->name, $other->owner, $field->id));
                }
            }

            $fields[$field->name] = $field;
            $nextOrder = max($nextOrder, $field->order) + 10;
        }

        foreach ($fields as $field) {
            $flag = \is_string($field->withheld) ? $fields[$field->withheld] ?? null : null;

            if (\is_string($field->withheld) && FieldType::Bool->value !== $flag?->type) {
                throw $context->error(\sprintf('Extend\ContentType("%s")::field("%s")', $this->id, $field->name), \sprintf('The field is withheld when "%s" is on, which isn\'t a bool field of the type.', $field->withheld));
            }
        }

        if (null !== $type->sourceLink && FieldType::String->value !== ($fields[$type->sourceLink] ?? null)?->type) {
            throw $context->error(\sprintf('Extend\ContentType("%s")::managed()', $this->id), \sprintf('The link "%s" isn\'t a string field of the type: declare it with ->field("%s", "string").', $type->sourceLink, $type->sourceLink));
        }

        uasort($fields, static fn (FieldDefinition $a, FieldDefinition $b): int => $a->order <=> $b->order);

        return new ContentTypeDefinition(
            id: $type->id,
            label: $type->label,
            pluralLabel: $type->pluralLabel,
            owner: $type->owner,
            capabilities: $type->capabilities,
            permalink: $type->permalink,
            sortField: $type->sortField,
            sortDirection: $type->sortDirection,
            fields: $fields,
            phrases: $type->phrases,
            managed: $type->managed,
            pages: $type->pages,
            urls: $type->urls,
            source: $type->source,
            sourceLink: $type->sourceLink,
            versioning: $type->versioning,
            groups: $type->groups,
        );
    }

    /**
     * A group's condition with its choices in one order, so two declarations listing them differently match.
     *
     * @param array<string, list<string|int>> $onlyWhen
     *
     * @return array<string, list<string>>
     */
    private function choices(array $onlyWhen): array
    {
        return array_map(static function (array $choices): array {
            $choices = array_map(strval(...), $choices);
            sort($choices);

            return $choices;
        }, $onlyWhen);
    }

    /**
     * The groups declared here, added to the type's. What needs the type's other fields (the condition's
     * field, its choices, a field using the group) is checked once every extension has declared its
     * fields (see {@see \Quire\Content\Internal\FieldGroupsPass}).
     */
    private function withGroups(ExtenderContext $context, ContentTypeDefinition $type): ContentTypeDefinition
    {
        if ([] === $this->groups) {
            return $type;
        }

        $groups = $type->groups;

        foreach ($this->groups as $name => $declaration) {
            $where = \sprintf('Extend\ContentType("%s")::group("%s")', $this->id, $name);
            $onlyWhen = $declaration['onlyWhen'];
            $choices = [] === $onlyWhen ? [] : reset($onlyWhen);
            $error = match (true) {
                '' === trim($name) => 'A group has a name: the one its fields give as "group:".',
                null !== $declaration['label'] && '' === trim($declaration['label']) => 'The label is left out, or says something.',
                [] !== $onlyWhen && (1 !== \count($onlyWhen) || !\is_string(array_key_first($onlyWhen))) => 'onlyWhen names one enum field of the type, with the choices the group applies to, e.g. ["kind" => ["Paper"]].',
                [] !== $onlyWhen && (!\is_array($choices) || [] === $choices || !array_is_list($choices) || !array_all($choices, static fn (mixed $choice): bool => \is_string($choice) || \is_int($choice))) => 'onlyWhen lists one or more choices of the field, e.g. ["kind" => ["Paper", "Whitepaper"]]: a group for any value is a group without a condition.',
                default => null,
            };

            if (null !== $error) {
                throw $context->error($where, $error);
            }

            /** @var array<string, list<string|int>> $onlyWhen */
            $group = new GroupDefinition($name, $context->id, $declaration['label'], $onlyWhen);
            $declared = $groups[$name] ?? null;

            if ($declared instanceof GroupDefinition && ($declared->label !== $group->label || $this->choices($declared->onlyWhen) !== $this->choices($group->onlyWhen))) {
                throw $context->error($where, \sprintf('The group is already declared by "%s", with another label or condition. A group is declared once.', $declared->owner));
            }

            $groups[$name] = $declared ?? $group;
        }

        return new ContentTypeDefinition(
            id: $type->id,
            label: $type->label,
            pluralLabel: $type->pluralLabel,
            owner: $type->owner,
            capabilities: $type->capabilities,
            permalink: $type->permalink,
            sortField: $type->sortField,
            sortDirection: $type->sortDirection,
            fields: $type->fields,
            phrases: $type->phrases,
            managed: $type->managed,
            pages: $type->pages,
            urls: $type->urls,
            source: $type->source,
            sourceLink: $type->sourceLink,
            versioning: $type->versioning,
            groups: $groups,
        );
    }

    /**
     * @param array<string, mixed> $declaration As collected by {@see field()}
     */
    private function fieldDefinition(ExtenderContext $context, array $declaration, int $defaultOrder): FieldDefinition
    {
        /** @var array{name: string, type: FieldType|string, default: mixed, required: bool, choices: list<string|int>, min: int|float|null, max: int|float|null, maxLength: ?int, sortable: bool, filterable: bool, label: ?string, help: ?string, group: ?string, widget: ?string, order: ?int, options: array<string, mixed>, id: ?string, withheld: bool|string} $d */
        $d = $declaration;
        $d['formerly'] = $this->formerly[$d['name']] ?? [];
        $where = \sprintf('Extend\ContentType("%s")::field("%s")', $this->id, $d['name']);
        $type = $d['type'] instanceof FieldType ? $d['type']->value : $d['type'];
        $types = $this->fieldTypes($context);
        $class = $types[$type] ?? throw $context->error($where, $this->unknownType($context, $type, array_keys($types)));
        $typeOwner = $this->fieldTypeOwner($context, $type);

        // A field of another extension's type depends on that extension: the type must be there whenever the field is.
        if (null !== $typeOwner && $typeOwner !== $context->id) {
            if (!\in_array($context->id, [ExtenderContext::SITE, ExtenderContext::CORE, ExtenderContext::ADMIN], true) && !\in_array($typeOwner, $context->requires, true)) {
                throw $context->error($where, \sprintf('The type "%s" is the extension "%s"\'s: add "%2$s" to the extension\'s requirements ("extra.quire.requires" in its composer.json).', $type, $typeOwner));
            }

            $context->appendToParameter(self::FIELD_TYPE_USES_PARAMETER, ['owner' => $typeOwner, 'by' => $context->id, 'type' => $type, 'contentType' => $this->id, 'field' => $d['name']]);
        }
        $accepted = FieldTypeInstances::get($class)->options();
        $accepting = fn (string $option): string => $this->quotedList(array_keys(array_filter($types, static fn (string $c): bool => \in_array($option, FieldTypeInstances::get($c)->options(), true))));
        $unknownOptions = array_diff(array_keys($d['options']), $accepted, ['choices', 'min', 'max', 'maxLength']);

        $error = match (true) {
            1 !== preg_match(self::FIELD_PATTERN, $d['name']) => 'Field names start with a lowercase letter, followed by up to 63 lowercase letters, digits or underscores.',
            [] !== $d['choices'] && !\in_array('choices', $accepted, true) => \sprintf('Choices only apply to fields of type %s.', $accepting('choices')),
            \count($d['choices']) !== \count(array_unique($d['choices'], \SORT_REGULAR)) => 'The choices must be different from each other.',
            (null !== $d['min'] || null !== $d['max']) && !\in_array('min', $accepted, true) => \sprintf('min and max only apply to %s fields.', $accepting('min')),
            null !== $d['min'] && null !== $d['max'] && $d['min'] > $d['max'] => 'min can\'t be larger than max.',
            null !== $d['maxLength'] && !\in_array('maxLength', $accepted, true) => \sprintf('maxLength only applies to %s fields.', $accepting('maxLength')),
            null !== $d['maxLength'] && $d['maxLength'] < 1 => 'maxLength must be at least 1.',
            [] !== $d['formerly'] && ExtenderContext::ADMIN !== $context->id => 'Only changes made in the admin rename fields, for now.',
            [] !== array_filter($d['formerly'], static fn (string $old): bool => 1 !== preg_match(self::FIELD_PATTERN, $old) || $old === $d['name']) => 'Former names are field names other than its own.',
            null !== $d['id'] && !SchemaIds::isValid($d['id']) => 'The ID must be a UUID in lowercase, e.g. "0192f5d4-7b6e-7c3a-9f1e-2d4b6a8c0e1f".',
            [] !== $unknownOptions => \sprintf('Fields of type "%s" have no option "%s".%s', $type, reset($unknownOptions), [] === array_diff($accepted, ['choices', 'min', 'max', 'maxLength']) ? '' : \sprintf(' Their options: %s.', implode(', ', array_diff($accepted, ['choices', 'min', 'max', 'maxLength'])))),
            ($d['sortable'] || $d['filterable']) && FieldType::String->value === $type && ($d['maxLength'] ?? 0) > self::MAX_INDEXED_LENGTH => \sprintf('Indexed string fields can have a maxLength of at most %d, so their index entries fit.', self::MAX_INDEXED_LENGTH),
            default => null,
        };

        if (null !== $error) {
            throw $context->error($where, $error);
        }

        $indexedString = ($d['sortable'] || $d['filterable']) && FieldType::String->value === $type;

        $field = new FieldDefinition(
            name: $d['name'],
            type: $type,
            owner: $context->id,
            required: $d['required'],
            choices: $d['choices'],
            min: $d['min'],
            max: $d['max'],
            maxLength: $d['maxLength'] ?? ($indexedString ? self::DEFAULT_INDEXED_LENGTH : null),
            sortable: $d['sortable'],
            filterable: $d['filterable'],
            label: $d['label'],
            help: $d['help'],
            group: $d['group'],
            widget: $d['widget'],
            order: $d['order'] ?? $defaultOrder,
            options: $d['options'],
            typeClass: $class,
            id: $d['id'] ?? SchemaIds::field('content-type', $this->id, $d['name']),
            formerly: array_values(array_unique($d['formerly'])),
            withheld: $d['withheld'],
        );

        $error = match (true) {
            $d['sortable'] && !$field->storage()->canBeSorted() => \sprintf('Fields of type "%s" can\'t be sortable.', $type),
            $d['filterable'] && !$field->storage()->canBeFiltered() => \sprintf('Fields of type "%s" can\'t be filterable.', $type),
            false !== $d['withheld'] && !$field->implementation() instanceof HoldsStorageObjectsInterface => 'Only fields that hold files can be withheld.',
            \is_string($d['withheld']) && (1 !== preg_match(self::FIELD_PATTERN, $d['withheld']) || $d['withheld'] === $d['name']) => 'withheld is true, or the name of the item\'s bool field that turns it on.',
            default => $field->implementation()->definitionError($field),
        };

        if (null !== $error) {
            throw $context->error($where, $error);
        }

        if (null === $d['default']) {
            return $field;
        }

        $default = $field->normalize($d['default']);
        $defaultError = $field->validate($default);

        if (null !== $defaultError) {
            throw $context->error($where, \sprintf('The default value doesn\'t fit the field: %s', $defaultError));
        }

        return new FieldDefinition(
            name: $field->name,
            type: $field->type,
            owner: $field->owner,
            default: $default,
            required: $field->required,
            choices: $field->choices,
            min: $field->min,
            max: $field->max,
            maxLength: $field->maxLength,
            sortable: $field->sortable,
            filterable: $field->filterable,
            label: $field->label,
            help: $field->help,
            group: $field->group,
            widget: $field->widget,
            order: $field->order,
            options: $field->options,
            typeClass: $field->typeClass,
            id: $field->id,
            formerly: $field->formerly,
            withheld: $field->withheld,
        );
    }

    /**
     * Core's field types and those extensions registered so far, by name.
     *
     * @return array<string, class-string<FieldTypeInterface>>
     */
    private function fieldTypes(ExtenderContext $context): array
    {
        $types = [];

        foreach (FieldType::cases() as $type) {
            $types[$type->value] = $type->class();
        }

        /** @var list<array{name: string, class: class-string<FieldTypeInterface>, owner: string}> $registered */
        $registered = $context->container()->getParameterBag()->all()[FieldTypes::PARAMETER] ?? [];

        foreach ($registered as $type) {
            $types[$type['name']] = $type['class'];
        }

        return $types;
    }

    /**
     * Why a field's type isn't known: the types there are, and for an extension's type ("<extension>.<type>")
     * of another extension, how to make it run whenever this one does, in case that extension provides it.
     *
     * @param list<string> $known
     */
    private function unknownType(ExtenderContext $context, string $type, array $known): string
    {
        $message = \sprintf('Unknown type "%s". Use one of: %s.', $type, implode(', ', $known));
        $provider = str_contains($type, '.') ? strstr($type, '.', true) : null;

        if (null === $provider || 'custom' === $provider || $provider === $context->id) {
            return $message;
        }

        $whose = ExtenderContext::SITE === $context->id ? 'the site\'s' : 'the extension\'s';

        return $message.\sprintf(' If the extension "%1$s" provides it, add "%1$s" to %2$s requirements ("extra.quire.requires" in %2$s composer.json), so it runs whenever this does.', $provider, $whose);
    }

    /**
     * The extension that declared a type, or null for core's.
     */
    private function fieldTypeOwner(ExtenderContext $context, string $type): ?string
    {
        /** @var list<array{name: string, class: string, owner: string}> $registered */
        $registered = $context->container()->getParameterBag()->all()[FieldTypes::PARAMETER] ?? [];

        foreach ($registered as $declared) {
            if ($declared['name'] === $type) {
                return $declared['owner'];
            }
        }

        return null;
    }

    /**
     * '"int" and "float"', or '"enum"'.
     *
     * @param list<string> $names
     */
    private function quotedList(array $names): string
    {
        $quoted = array_map(static fn (string $name): string => '"'.$name.'"', $names);
        $last = array_pop($quoted);

        return [] === $quoted ? (string) $last : implode(', ', $quoted).' and '.$last;
    }

    /**
     * @param list<string> $capabilities
     *
     * @return list<string> Without duplicates
     */
    private function validCapabilities(ExtenderContext $context, string $where, array $capabilities): array
    {
        foreach ($capabilities as $capability) {
            if (1 !== preg_match(self::CAPABILITY_PATTERN, $capability)) {
                throw $context->error($where, \sprintf('"%s" isn\'t a valid capability: use lowercase letters, digits and underscores, e.g. "commentable".', $capability));
            }
        }

        return array_values(array_unique($capabilities));
    }

    private function validatePermalink(ExtenderContext $context, string $where, string $pattern, bool $hierarchical): void
    {
        try {
            PermalinkPattern::parse($pattern, $hierarchical);
        } catch (\InvalidArgumentException $e) {
            throw $context->error($where, $e->getMessage());
        }
    }
}
