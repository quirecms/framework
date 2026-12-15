<?php

declare(strict_types=1);

namespace Quire\Tests\Content;

use PHPUnit\Framework\TestCase;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Internal\Fields;
use Quire\Content\Type\ContentTypeDefinition;
use Quire\Content\Type\GroupDefinition;

/**
 * A required field of a group that doesn't apply to the item, by its kind as saved, isn't required of it.
 */
final class RequiredByKindTest extends TestCase
{
    public function testRequiredOnlyForTheKindsItsGroupAppliesTo(): void
    {
        $type = $this->type(['Paper', 'Technical note'], ['Paper']);

        self::assertSame([], Fields::violations($type, null, ['kind' => 'Technical note']), 'Not a paper: its DOI isn\'t asked.');
        self::assertSame(['fields.doi' => 'A value is required.'], Fields::violations($type, null, ['kind' => 'Paper']));
    }

    public function testTheKindAsItWillBeSavedDecides(): void
    {
        $type = $this->type(['Paper', 'Technical note'], ['Paper']);
        $paper = ['kind' => 'Paper', 'doi' => '10.1/x'];

        // Before and after are the item's fields; a removed field is missing after
        self::assertSame([], Fields::violations($type, $paper, ['kind' => 'Technical note']), 'Now a note: its DOI may go.');
        self::assertSame(['fields.doi' => 'A value is required, so it can\'t be removed.'], Fields::violations($type, $paper, ['kind' => 'Paper']), 'Still a paper.');
        self::assertSame([], Fields::violations($type, $paper, []), 'Without a kind any more: no group with a condition applies.');
        self::assertSame(['fields.doi' => 'A value is required.'], Fields::violations($type, ['kind' => 'Technical note'], ['kind' => 'Paper']), 'Made a paper: its DOI is asked.');
        self::assertSame([], Fields::violations($type, ['kind' => 'Paper'], ['kind' => 'Paper', 'title_note' => 'x']), 'A paper saved before the DOI was required isn\'t blocked by other changes.');
    }

    public function testAnItemWithoutAKindGetsNoGroupWithACondition(): void
    {
        $type = $this->type(['Paper', 'Technical note'], ['Paper']);

        self::assertSame([], Fields::violations($type, null, []));
        self::assertFalse($type->applies($this->field($type, 'doi'), ['kind' => '']));
        self::assertTrue($type->applies($this->field($type, 'title_note'), []), 'A field without a group always applies.');
    }

    public function testNumberChoicesAreComparedAsStored(): void
    {
        $type = $this->type([1, 2, 3], [2]);

        self::assertSame(['fields.doi' => 'A value is required.'], Fields::violations($type, null, ['kind' => 2]));
        self::assertTrue($type->applies($this->field($type, 'doi'), ['kind' => '2']), 'A form posts "2" for the choice 2: it applies, so its required field is asked.');
        self::assertFalse($type->applies($this->field($type, 'doi'), ['kind' => '3']));

        $declaredAsText = $this->type([1, 2, 3], ['2']);
        self::assertTrue($declaredAsText->applies($this->field($declaredAsText, 'doi'), ['kind' => 2]));
    }

    public function testTextChoicesThatLookLikeNumbersStayText(): void
    {
        $type = $this->type(['1', '2'], ['2']);

        self::assertTrue($type->applies($this->field($type, 'doi'), ['kind' => '2']));
        self::assertTrue($type->applies($this->field($type, 'doi'), ['kind' => 2]));
        self::assertFalse($type->applies($this->field($type, 'doi'), ['kind' => '02']));
    }

    /**
     * @param list<string|int> $choices
     * @param list<string|int> $paper   The kinds the "Paper" group applies to
     */
    private function type(array $choices, array $paper): ContentTypeDefinition
    {
        return new ContentTypeDefinition(
            id: 'publication',
            label: 'Publication',
            pluralLabel: 'Publications',
            owner: 'core',
            capabilities: [],
            permalink: '/publication/{slug}',
            sortField: 'published_at',
            sortDirection: 'desc',
            fields: [
                'kind' => new FieldDefinition('kind', 'enum', 'core', choices: $choices),
                'title_note' => new FieldDefinition('title_note', 'string', 'core'),
                'doi' => new FieldDefinition('doi', 'string', 'core', required: true, group: 'Paper'),
            ],
            groups: ['Paper' => new GroupDefinition('Paper', 'core', onlyWhen: ['kind' => $paper])],
        );
    }

    private function field(ContentTypeDefinition $type, string $name): FieldDefinition
    {
        $field = $type->field($name);
        self::assertInstanceOf(FieldDefinition::class, $field);

        return $field;
    }
}
