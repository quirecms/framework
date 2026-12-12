<?php

declare(strict_types=1);

namespace Quire\Tests\Extend;

use PHPUnit\Framework\Attributes\TestWith;
use Quire\Content\Content;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Field\FieldType;
use Quire\Content\Permalink\ContentUrlsInterface;
use Quire\Content\Type\Capability;
use Quire\Content\Type\ContentTypeDefinition;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Content\Type\Exception\UnknownContentTypeException;
use Quire\Content\Type\Versioning;
use Quire\Extend\ContentType;
use Quire\Extend\ExtenderContext;
use Quire\Extend\ExtenderException;
use Quire\Extend\FieldTypes;
use Quire\Fixtures\Hello\Field\AttachmentField;
use Quire\Schema\SchemaIds;

final class ContentTypeTest extends ExtenderTestCase
{
    public function testRegistersATypeWithDefaults(): void
    {
        $this->apply(new ContentType('product_line'));

        $type = $this->registry()->get('product_line');
        self::assertSame('Product line', $type->label);
        self::assertSame('Product lines', $type->pluralLabel);
        self::assertSame('acme-reviews', $type->owner);
        self::assertSame([], $type->capabilities);
        self::assertSame('/product-line/{slug}', $type->permalink);
        self::assertSame(['published_at', 'desc'], [$type->sortField, $type->sortDirection]);
    }

    public function testHierarchicalDefaults(): void
    {
        $this->apply(new ContentType('doc')->capabilities(Capability::HIERARCHICAL));

        $type = $this->registry()->get('doc');
        self::assertSame('/doc/{path}', $type->permalink);
        self::assertSame(['position', 'asc'], [$type->sortField, $type->sortDirection]);
    }

    public function testRegistersAConfiguredType(): void
    {
        $this->apply(new ContentType('product')
            ->label('Product', 'Products')
            ->capabilities(Capability::REVISIONS, Capability::LISTABLE)
            ->addCapabilities('reviewable', Capability::LISTABLE)
            ->permalink('/shop/{year}/{slug}.html')
            ->sortBy('title'));

        $registry = $this->registry();
        $type = $registry->get('product');
        self::assertSame(['revisions', 'listable', 'reviewable'], $type->capabilities);
        self::assertTrue($type->has('reviewable'));
        self::assertFalse($type->has(Capability::HIERARCHICAL));
        self::assertSame('/shop/{year}/{slug}.html', $type->permalink);
        self::assertSame(['title', 'asc'], [$type->sortField, $type->sortDirection]);
        self::assertSame(['product'], array_keys($registry->withCapability('reviewable')));
        self::assertSame([], $registry->withCapability(Capability::HIERARCHICAL));
    }

    public function testAddsCapabilitiesToAnExistingType(): void
    {
        new ContentType('post')->capabilities(Capability::LISTABLE)
            ->extend(new ExtenderContext(ExtenderContext::CORE, __DIR__, $this->container, []));

        $this->apply(ContentType::existing('post')->addCapabilities('commentable', Capability::LISTABLE));

        $post = $this->registry()->get('post');
        self::assertSame(['listable', 'commentable'], $post->capabilities);
        self::assertSame('core', $post->owner, 'The type still belongs to whoever registered it.');
    }

    public function testDeclaresFields(): void
    {
        $this->apply(new ContentType('product')
            ->field('price', 'float', default: 10, required: true, min: 0, sortable: true, label: 'Price', group: 'pricing')
            ->field('sku', FieldType::String, filterable: true)
            ->field('notes', 'text', widget: 'textarea', order: -10)
            ->field('launch', 'datetime', default: new \DateTimeImmutable('2026-01-01 12:00', new \DateTimeZone('Europe/Berlin')))
            ->sortBy('fields.price', 'desc'));

        $type = $this->registry()->get('product');
        self::assertSame(['notes', 'price', 'sku', 'launch'], array_keys($type->fields), 'Declaration order, unless an order is given.');

        $price = $type->field('price');
        self::assertNotNull($price);
        self::assertSame(['float', 10.0, true, 0, 'acme-reviews', 'Price', 'pricing'], [$price->type, $price->default, $price->required, $price->min, $price->owner, $price->label, $price->group]);
        self::assertTrue($price->isIndexed());
        self::assertSame(255, $type->field('sku')?->maxLength, 'Indexed strings get a length limit, so index entries fit.');
        self::assertNull($type->field('notes')?->maxLength);
        self::assertSame('2026-01-01T11:00:00+00:00', $type->field('launch')?->default);
        self::assertSame(['fields.price', 'desc'], [$type->sortField, $type->sortDirection]);
    }

    public function testAddsFieldsToAnExistingType(): void
    {
        new ContentType('post')->field('subtitle', 'string')
            ->extend(new ExtenderContext(ExtenderContext::CORE, __DIR__, $this->container, []));

        $this->apply(ContentType::existing('post')->field('rating', 'int', min: 1, max: 5));

        $post = $this->registry()->get('post');
        self::assertSame(['subtitle', 'rating'], array_keys($post->fields));
        self::assertSame(['core', 'acme-reviews'], [$post->field('subtitle')?->owner, $post->field('rating')?->owner]);
        self::assertSame([0, 10], [$post->field('subtitle')?->order, $post->field('rating')?->order]);
    }

    public function testInvalidFields(): void
    {
        $fails = fn (ContentType $extender, string $message) => $this->assertExtenderFails($extender, $message);

        $fails(new ContentType('product')->field('Price', 'float'), 'Field names start with a lowercase letter');
        $fails(new ContentType('product')->field('price', 'money'), 'Unknown type "money". Use one of: string, text, int, float, bool, enum, list, date, datetime, json, relation.');
        $fails(new ContentType('product')->field('size', 'enum'), 'Fields of type "enum" need a list of choices.');
        $fails(new ContentType('product')->field('size', 'string', choices: ['s']), 'Choices only apply to fields of type "enum".');
        $fails(new ContentType('product')->field('size', 'enum', choices: ['s', 's']), 'The choices must be different from each other.');
        $fails(new ContentType('product')->field('name', 'string', min: 1), 'min and max only apply to "int" and "float" fields.');
        $fails(new ContentType('product')->field('price', 'int', min: 5, max: 1), 'min can\'t be larger than max.');
        $fails(new ContentType('product')->field('price', 'int', maxLength: 5), 'maxLength only applies to "string", "text" and "list" fields.');
        $fails(new ContentType('product')->field('notes', 'text', sortable: true), 'Fields of type "text" can\'t be sortable.');
        $fails(new ContentType('product')->field('tags', 'list', sortable: true), 'Fields of type "list" can\'t be sortable.');
        $fails(new ContentType('product')->field('data', 'json', filterable: true), 'Fields of type "json" can\'t be filterable.');
        $fails(new ContentType('product')->field('name', 'string', maxLength: 2000, filterable: true), 'Indexed string fields can have a maxLength of at most 1000');
        $fails(new ContentType('product')->field('price', 'int', default: 'free'), 'The default value doesn\'t fit the field: Expected a whole number.');
        $fails(new ContentType('product')->field('price', 'int', default: 0, min: 1), 'The default value doesn\'t fit the field: At least 1.');
        $fails(new ContentType('product')->field('price', 'int')->sortBy('fields.price'), 'Listings can only be sorted by fields declared with "sortable: true", which "fields.price" isn\'t.');
        $fails(new ContentType('product')->field('a', 'int')->field('a', 'int'), 'The field is already declared by "acme-reviews".');
    }

    public function testInvalidRegistrations(): void
    {
        $this->assertExtenderFails(new ContentType('Product'), 'Type IDs start with a lowercase letter');
        $this->assertExtenderFails(new ContentType('product-line'), 'Type IDs start with a lowercase letter');
        $this->assertExtenderFails(new ContentType('product')->capabilities('Listable'), '"Listable" isn\'t a valid capability');
        $this->assertExtenderFails(new ContentType('product')->permalink('products/{slug}'), 'must start with "/"');
        $this->assertExtenderFails(new ContentType('product')->permalink('/Products/{slug}'), 'must start with "/"');
        $this->assertExtenderFails(new ContentType('product')->permalink('/products/{name}'), 'uses the unknown placeholder {name}. Use: {slug}, {path}, {id}, {year}, {month}, {day}.');
        $this->assertExtenderFails(new ContentType('product')->permalink('/products/{year}'), 'needs {slug}, {path} or {id}');
        $this->assertExtenderFails(new ContentType('product')->permalink('/{slug}/{slug}'), 'uses a placeholder more than once');
        $this->assertExtenderFails(new ContentType('product')->permalink('/{path}'), 'uses {path}, which only hierarchical types have');
        $this->assertExtenderFails(new ContentType('product')->sortBy('price'), 'Listings can\'t be sorted by "price". Use one of: published_at, created_at, updated_at, title, position, or a sortable field as "fields.<name>".');
        // @phpstan-ignore argument.type (testing the runtime check)
        $this->assertExtenderFails(new ContentType('product')->sortBy('title', 'up'), 'The sort direction is "asc" or "desc".');
    }

    public function testATypeWordsItsPhrases(): void
    {
        $this->apply(new ContentType('product')->label('Product', 'Products')->phrases(['new' => 'New product', 'count' => '{count, plural, one {# product} other {# products}}']));

        self::assertSame(['new' => 'New product', 'count' => '{count, plural, one {# product} other {# products}}'], $this->registry()->get('product')->phrases);
    }

    public function testPhrasesAreCheckedWhenTheTypeIsDeclared(): void
    {
        $this->assertExtenderFails(new ContentType('product')->phrases(['create' => 'New product']), '"create" isn\'t a phrase a type words. Phrases: new, all, count, search, empty.');
        $this->assertExtenderFails(new ContentType('product')->phrases(['new' => ' ']), 'The phrase "new" is empty.');
        $this->assertExtenderFails(new ContentType('product')->phrases(['count' => 'Some products']), 'The phrase "count" says how many with {count}');
        $this->assertExtenderFails(new ContentType('product')->phrases(['new' => 'New {product']), 'The phrase "new" isn\'t an ICU message (');
        $this->assertExtenderFails(new ContentType('product')->phrases(['count' => '{count, plural, one {# product}']), 'The phrase "count" isn\'t an ICU message (');

        $this->apply(new ContentType('product'));

        $this->assertExtenderFails(ContentType::existing('product')->phrases(['new' => 'New thing']), 'Only capabilities and fields can be added to a type registered elsewhere.');
    }

    public function testDuplicateTypesAreRejected(): void
    {
        $this->apply(new ContentType('product'));

        $this->assertExtenderFails(new ContentType('product'), 'The type is already registered by "acme-reviews". To add capabilities to it, use Extend\ContentType::existing("product").');
    }

    public function testInvalidModifications(): void
    {
        $this->assertExtenderFails(ContentType::existing('product')->addCapabilities('reviewable'), 'No content type with this ID is registered yet');

        $this->apply(new ContentType('product'));

        $this->assertExtenderFails(ContentType::existing('product')->permalink('/p/{slug}'), 'Only capabilities and fields can be added to a type registered elsewhere.');
        $this->assertExtenderFails(ContentType::existing('product')->addCapabilities(Capability::HIERARCHICAL), 'Only the extension that registers a type can make it hierarchical.');
        $this->assertExtenderFails(ContentType::existing('product')->managed(), 'Only the extension that registers a type can make it managed.');
    }

    public function testAManagedTypeKeepsItsFlagAndTakesNoFieldsFromElsewhere(): void
    {
        $this->apply(new ContentType('doc')->field('version', 'string')->managed());
        $this->apply(ContentType::existing('doc')->addCapabilities('commentable'));

        self::assertTrue($this->registry()->get('doc')->managed);
        $this->assertExtenderFails(ContentType::existing('doc')->field('extra', 'string'), '"acme-reviews" manages this type: only its code writes the items, so fields added elsewhere could never be filled.');
    }

    public function testAManagedTypeSaysWhereItsItemsComeFrom(): void
    {
        $this->apply(new ContentType('doc')->field('html_url', 'string')->managed(source: 'GitHub', link: 'html_url'));

        $doc = $this->registry()->get('doc');
        self::assertSame(['GitHub', 'html_url'], [$doc->source, $doc->sourceLink]);
        self::assertSame(['GitHub', 'html_url'], [ContentTypeDefinition::fromArray($doc->toArray())->source, ContentTypeDefinition::fromArray($doc->toArray())->sourceLink]);

        $before = $doc->toArray();
        unset($before['source'], $before['source_link']);
        self::assertNull(ContentTypeDefinition::fromArray($before)->source, 'A type stored before they existed has neither.');
        self::assertNull(ContentTypeDefinition::fromArray($before)->sourceLink);
    }

    public function testAManagedTypesLinkIsOneOfItsStringFields(): void
    {
        $this->assertExtenderFails(new ContentType('doc')->managed(source: 'GitHub', link: 'html_url'), 'The link "html_url" isn\'t a string field of the type');
        $this->assertExtenderFails(new ContentType('guide')->field('stars', 'int')->managed(link: 'stars'), 'The link "stars" isn\'t a string field of the type');
    }

    public function testATypeSaysHowItsItemsAreVersionsOfOneAnother(): void
    {
        $this->apply($this->versioned());
        $this->apply(ContentType::existing('doc')->addCapabilities('commentable')->field('note', 'string'));

        $doc = $this->registry()->get('doc');
        self::assertEquals(new Versioning('version', ['product', 'path'], 'latest'), $doc->versioning, 'An extension adding to the type keeps it.');
        self::assertEquals($doc->versioning, ContentTypeDefinition::fromArray($doc->toArray())->versioning);

        $before = $doc->toArray();
        unset($before['versioning']);
        self::assertNull(ContentTypeDefinition::fromArray($before)->versioning, 'A type stored before it existed has none.');
        $this->assertExtenderFails(ContentType::existing('doc')->versionedBy('version', of: ['path'], newest: 'latest'), 'Only the extension that registers a type can say how its items are versions of one another.');
    }

    /**
     * @param list<string> $of
     */
    #[TestWith(['gone', ['path'], 'latest', '"gone" isn\'t a string field of the type'])]
    #[TestWith(['latest', ['path'], 'latest', '"latest" isn\'t a string field of the type'])]
    #[TestWith(['version', ['path'], 'version', '"version" isn\'t a bool field of the type declared with "filterable: true"'])]
    #[TestWith(['version', ['path'], 'draft', '"draft" isn\'t a bool field of the type declared with "filterable: true"'])]
    #[TestWith(['version', [], 'latest', '"of" names the fields that are equal'])]
    #[TestWith(['version', ['path', 'path'], 'latest', '"of" names each field once'])]
    #[TestWith(['version', ['path', 'version'], 'latest', '"of" names each field once'])]
    #[TestWith(['version', ['path', 'gone'], 'latest', '"gone" in "of" isn\'t a field of the type.'])]
    #[TestWith(['version', ['path', 'products'], 'latest', '"products" in "of" links to several items'])]
    #[TestWith(['version', ['topics'], 'latest', '"topics" in "of" is a list'])]
    #[TestWith(['version', ['file'], 'latest', '"file" in "of" needs "filterable: true"'])]
    public function testVersionsNeedFieldsThatCanTellThemApart(string $field, array $of, string $newest, string $message): void
    {
        $this->assertExtenderFails($this->versioned()->versionedBy($field, of: $of, newest: $newest), $message);
    }

    private function versioned(): ContentType
    {
        return new ContentType('doc')
            ->field('product', 'relation', options: ['types' => ['product'], 'multiple' => false])
            ->field('products', 'relation', options: ['types' => ['product']])
            ->field('path', 'string', filterable: true)
            ->field('file', 'string')
            ->field('topics', 'list', filterable: true)
            ->field('version', 'string')
            ->field('latest', 'bool', filterable: true)
            ->field('draft', 'bool')
            ->versionedBy('version', of: ['product', 'path'], newest: 'latest');
    }

    public function testATypeWithoutPagesKeepsItAndCantBeListed(): void
    {
        $this->apply(new ContentType('person')->pages(false));
        $this->apply(new ContentType('product'));

        self::assertFalse($this->registry()->get('person')->pages, 'Its items have no pages by default.');
        self::assertTrue($this->registry()->get('product')->pages, 'Types have pages unless they say otherwise.');

        $this->apply(ContentType::existing('person')->addCapabilities('commentable'));
        self::assertFalse($this->registry()->get('person')->pages, 'An extension adding to it keeps it.');

        $listable = 'A type without pages can\'t be listable: its list would link to items that have no page. Leave out Capability::LISTABLE, or give the type pages.';
        $this->assertExtenderFails(new ContentType('author')->pages(false)->capabilities(Capability::LISTABLE), $listable);
        $this->assertExtenderFails(ContentType::existing('person')->addCapabilities(Capability::LISTABLE), $listable);
        $this->assertExtenderFails(ContentType::existing('product')->pages(false), 'Only capabilities and fields can be added to a type registered elsewhere.');
    }

    public function testATypeCanTakeItsUrlsFromItsExtension(): void
    {
        $this->apply(new ContentType('doc')->urls(DocUrls::class));

        $doc = $this->registry()->get('doc');
        self::assertSame(DocUrls::class, $doc->urls);
        self::assertSame('', $doc->permalink, 'No pattern.');
        self::assertTrue($doc->pages);
        self::assertSame([['type' => 'doc']], $this->container->getDefinition(DocUrls::class)->getTag(ContentType::URLS_TAG), 'Its resolver is found by type.');

        $this->assertExtenderFails(new ContentType('guide')->urls(DocUrls::class)->permalink('/guides/{slug}'), 'A type has a permalink pattern or URLs from its extension (urls()), not both.');
        $this->assertExtenderFails(new ContentType('guide')->urls(\stdClass::class), 'urls() takes a class implementing Quire\\Content\\Permalink\\ContentUrlsInterface.'); // @phpstan-ignore argument.type (testing the runtime check)
        $this->assertExtenderFails(new ContentType('guide')->urls(DocUrls::class)->capabilities(Capability::LISTABLE), 'A type whose extension gives its URLs (urls()) isn\'t listable');
        $this->assertExtenderFails(ContentType::existing('doc')->addCapabilities(Capability::LISTABLE), 'Its extension gives its URLs (urls()), so it isn\'t listable');
        $this->apply(new ContentType('product'));
        $this->assertExtenderFails(ContentType::existing('product')->urls(DocUrls::class), 'Only capabilities and fields can be added to a type registered elsewhere.');
    }

    public function testUnknownTypesSuggestCloseMatches(): void
    {
        $this->apply(new ContentType('product'));

        $this->expectException(UnknownContentTypeException::class);
        $this->expectExceptionMessageIsOrContains('No content type "prodcut" is registered. Register it with Extend\ContentType in extend.php, or enable the extension that provides it. Did you mean "product"?');

        $this->registry()->get('prodcut');
    }

    public function testFieldsGetStableIdsFromTheirNamesWhoeverDeclaresThem(): void
    {
        $this->apply(new ContentType('event')->field('venue', FieldType::String)->field('seats', FieldType::Int));
        $byExtension = $this->registry()->get('event')->fields;

        // The same type declared by the site instead: moved out of an extension, it keeps its identity
        $this->setUp();
        new ContentType('event')->field('venue', FieldType::String)->field('seats', FieldType::Int)->extend(new ExtenderContext(ExtenderContext::SITE, __DIR__, $this->container, []));
        $bySite = $this->registry()->get('event')->fields;

        self::assertSame(SchemaIds::field('content-type', 'event', 'venue'), $byExtension['venue']->id);
        // Stored IDs depend on this value: never update it to match a changed implementation
        self::assertSame('1826db0c-92d8-5e52-9a89-965b19bf23c8', $byExtension['venue']->id, 'UUIDv5, as other implementations make it.');
        self::assertSame([$byExtension['venue']->id, $byExtension['seats']->id], [$bySite['venue']->id, $bySite['seats']->id]);
        self::assertNotSame($byExtension['venue']->id, $byExtension['seats']->id);
    }

    public function testAFieldCanBeGivenItsId(): void
    {
        $this->apply(new ContentType('event')->field('venue', FieldType::String, id: '0192f5d4-7b6e-7c3a-9f1e-2d4b6a8c0e1f'));

        self::assertSame('0192f5d4-7b6e-7c3a-9f1e-2d4b6a8c0e1f', $this->registry()->get('event')->fields['venue']->id);
    }

    public function testAFieldsIdMustBeAUuidAndUniqueInItsType(): void
    {
        $this->assertExtenderFails(new ContentType('event')->field('venue', FieldType::String, id: 'Venue'), 'The ID must be a UUID in lowercase');
        $this->assertExtenderFails(
            new ContentType('event')->field('venue', FieldType::String)->field('place', FieldType::String, id: SchemaIds::field('content-type', 'event', 'venue')),
            'The field "venue" (of "acme-reviews") already has the ID',
        );
    }

    public function testAFileFieldIsWithheldAlwaysOrByTheItemsBoolField(): void
    {
        $this->apply(new FieldTypes()->type('acme-reviews.attachment', AttachmentField::class));
        $this->apply(new ContentType('report')
            ->field('pdf', 'acme-reviews.attachment', withheld: 'gated')
            ->field('gated', FieldType::Bool)
            ->field('appendix', 'acme-reviews.attachment', withheld: true)
            ->field('cover', 'acme-reviews.attachment'));
        $fields = $this->registry()->get('report')->fields;

        self::assertSame([true, false, false], [$fields['pdf']->isWithheld(['gated' => true]), $fields['pdf']->isWithheld(['gated' => false]), $fields['pdf']->isWithheld([])], 'Per item, by its flag; off when unset.');
        self::assertTrue($fields['appendix']->isWithheld([]));
        self::assertFalse($fields['cover']->isWithheld(['gated' => true]));
        self::assertSame('gated', FieldDefinition::fromArray($fields['pdf']->toArray())->withheld, 'Kept through the compiled container.');
    }

    public function testOnlyFilesAreWithheldAndOnlyByABoolField(): void
    {
        $fails = function (ContentType $type, string $message): void {
            $this->setUp();
            $this->apply(new FieldTypes()->type('acme-reviews.attachment', AttachmentField::class));
            $this->assertExtenderFails($type, $message);
        };

        $fails(new ContentType('report')->field('title2', FieldType::String, withheld: true), 'Only fields that hold files can be withheld.');
        $fails(new ContentType('report')->field('pdf', 'acme-reviews.attachment', withheld: 'Gated'), 'withheld is true, or the name of the item\'s bool field');
        $fails(new ContentType('report')->field('pdf', 'acme-reviews.attachment', withheld: 'pdf'), 'withheld is true, or the name of the item\'s bool field');
        $fails(new ContentType('report')->field('pdf', 'acme-reviews.attachment', withheld: 'gated'), 'The field is withheld when "gated" is on, which isn\'t a bool field of the type.');
        $fails(new ContentType('report')->field('pdf', 'acme-reviews.attachment', withheld: 'gated')->field('gated', FieldType::String), 'which isn\'t a bool field of the type.');
    }

    public function testOnlyTheAdminRenamesFields(): void
    {
        $this->assertExtenderFails(new ContentType('event')->field('place', FieldType::String)->formerly('place', ['venue']), 'Only changes made in the admin rename fields');

        new ContentType('event')->field('place', FieldType::String)->formerly('place', ['venue'])->extend(new ExtenderContext(ExtenderContext::ADMIN, __DIR__, $this->container, []));

        self::assertSame(['place', 'venue'], $this->registry()->get('event')->fields['place']->names());
    }

    public function testFormerNamesAreOtherFieldNamesAndNoOtherFieldsNames(): void
    {
        $admin = fn (ContentType $type): null => $type->extend(new ExtenderContext(ExtenderContext::ADMIN, __DIR__, $this->container, []));

        foreach ([
            'Former names are field names other than its own.' => new ContentType('event')->field('place', FieldType::String)->formerly('place', ['place']),
            'Former names are field names other than its own' => new ContentType('event')->field('place', FieldType::String)->formerly('place', ['Venue']),
            'The name "seats" is the field "place"\'s, now or before.' => new ContentType('event')->field('place', FieldType::String)->formerly('place', ['seats'])->field('seats', FieldType::Int),
        ] as $message => $type) {
            $this->setUp();

            try {
                $admin($type);
                self::fail('Refused: '.$message);
            } catch (ExtenderException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    private function registry(): ContentTypeRegistry
    {
        /** @var array<string, array<string, mixed>> $types */
        $types = $this->container->getParameterBag()->all()[ContentTypeRegistry::PARAMETER];

        return new ContentTypeRegistry($types);
    }
}

final class DocUrls implements ContentUrlsInterface
{
    public function path(Content $item): string
    {
        return '/docs/'.$item->slug;
    }

    public function listed(Content $item): bool
    {
        return true;
    }
}
