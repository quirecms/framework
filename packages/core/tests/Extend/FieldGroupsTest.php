<?php

declare(strict_types=1);

namespace Quire\Tests\Extend;

use Quire\Content\Internal\FieldGroupsPass;
use Quire\Content\Type\ContentTypeDefinition;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Content\Type\GroupDefinition;
use Quire\Extend\ContentType;
use Quire\Extend\ExtenderContext;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

final class FieldGroupsTest extends ExtenderTestCase
{
    public function testAGroupIsDeclaredWithItsLabelAndCondition(): void
    {
        $this->apply($this->publication()->group('Paper', label: 'Paper details', onlyWhen: ['kind' => ['Paper', 'Whitepaper']]));
        new FieldGroupsPass()->process($this->container);

        $group = $this->type()->group('Paper');
        self::assertInstanceOf(GroupDefinition::class, $group);
        self::assertSame(['Paper', 'acme-reviews', 'Paper details', ['kind' => ['Paper', 'Whitepaper']]], [$group->name, $group->owner, $group->label, $group->onlyWhen]);
        self::assertNull($this->type()->group('Cover'), 'A group fields name but nobody declares stays a plain name.');
    }

    public function testTheCompiledFormOfAnEarlierVersionHasNoGroups(): void
    {
        $this->apply($this->publication());
        $data = $this->type()->toArray();
        unset($data['groups']);

        self::assertSame([], ContentTypeDefinition::fromArray($data)->groups);
    }

    public function testItsShapeIsCheckedAsItIsDeclared(): void
    {
        $this->assertExtenderFails($this->publication()->group(' '), 'A group has a name');
        $this->assertExtenderFails($this->publication()->group('Paper', label: ''), 'The label is left out, or says something.');
        $this->assertExtenderFails($this->publication()->group('Paper', onlyWhen: ['kind' => ['Paper'], 'cover' => ['x']]), 'onlyWhen names one enum field of the type');
        // @phpstan-ignore argument.type (testing the runtime check)
        $this->assertExtenderFails($this->publication()->group('Paper', onlyWhen: [['Paper']]), 'onlyWhen names one enum field of the type');
        $this->assertExtenderFails($this->publication()->group('Paper', onlyWhen: ['kind' => []]), 'onlyWhen lists one or more choices of the field');
        // @phpstan-ignore argument.type (testing the runtime check)
        $this->assertExtenderFails($this->publication()->group('Paper', onlyWhen: ['kind' => null]), 'a group for any value is a group without a condition');
        // @phpstan-ignore argument.type (testing the runtime check)
        $this->assertExtenderFails($this->publication()->group('Paper', onlyWhen: ['kind' => [null]]), 'onlyWhen lists one or more choices of the field');
        // @phpstan-ignore argument.type (testing the runtime check)
        $this->assertExtenderFails($this->publication()->group('Paper', onlyWhen: ['kind' => 'Paper']), 'onlyWhen lists one or more choices of the field');
    }

    public function testAGroupIsDeclaredOnce(): void
    {
        $this->apply($this->publication()->group('Paper', onlyWhen: ['kind' => ['Paper']]));
        $this->apply(ContentType::existing('publication')->group('Paper', onlyWhen: ['kind' => ['Paper']]));
        self::assertSame(['kind' => ['Paper']], $this->type()->group('Paper')?->onlyWhen, 'The same declaration again changes nothing.');

        $this->setUp();
        $this->apply($this->publication()->group('Paper', onlyWhen: ['kind' => ['Paper', 'Whitepaper']]));
        $this->apply(ContentType::existing('publication')->group('Paper', onlyWhen: ['kind' => ['Whitepaper', 'Paper']]));
        self::assertSame(['kind' => ['Paper', 'Whitepaper']], $this->type()->group('Paper')?->onlyWhen, 'Its choices in another order are the same declaration; the first is kept.');

        $this->assertExtenderFails(ContentType::existing('publication')->group('Paper', onlyWhen: ['kind' => ['Whitepaper']]), 'The group is already declared by "acme-reviews", with another label or condition.');
    }

    public function testTheConditionIsCheckedOnceEveryExtensionDeclaredItsFields(): void
    {
        $this->assertPassFails($this->publication()->group('Paper', onlyWhen: ['format' => ['Paper']]), 'Extend\ContentType("publication")::group("Paper"): It applies when "format" has some values, but the type has no field "format".');

        $this->setUp();
        $this->assertPassFails($this->publication()->group('Paper', onlyWhen: ['title_note' => ['Paper']]), '"title_note" is a field of type "string": a group applies to the choices of an enum field.');

        $this->setUp();
        $this->assertPassFails($this->publication()->group('Paper', onlyWhen: ['kind' => ['Poster']]), '"Poster" isn\'t a choice of "kind". Its choices: "Paper", "Whitepaper", "Technical note".');

        $this->setUp();
        $this->assertPassFails(new ContentType('publication')->field('kind', 'enum', choices: ['Paper', 'Note'], group: 'Paper')->field('doi', 'string', group: 'Paper')->group('Paper', onlyWhen: ['kind' => ['Paper']]), '"kind" is in the group itself: it would hide the field that shows it.');

        $this->setUp();
        $this->assertPassFails(
            new ContentType('publication')->field('kind', 'enum', choices: ['Paper', 'Note'])->field('format', 'enum', choices: ['Print', 'PDF'], group: 'Paper')->field('pages', 'int', group: 'Print')
                ->group('Paper', onlyWhen: ['kind' => ['Paper']])->group('Print', onlyWhen: ['format' => ['Print']]),
            '"format" is in the group "Paper", which is itself shown only sometimes: a condition can\'t depend on another.',
        );

        $this->setUp();
        $this->assertPassFails($this->publication()->group('Case study'), 'No field of the type is in it.');
    }

    public function testOneFieldDecidesWhichGroupsApply(): void
    {
        $this->assertPassFails(
            $this->publication()->field('format', 'enum', choices: ['Print', 'PDF'])->field('pages', 'int', group: 'Print')
                ->group('Paper', onlyWhen: ['kind' => ['Paper']])->group('Print', onlyWhen: ['format' => ['Print']]),
            'Extend\ContentType("publication")::group("Print"): field groups of "publication" depend on "kind" (group "Paper") and "format": one field decides which groups apply.',
        );
    }

    public function testTheConditionsFieldMayComeFromAnotherExtension(): void
    {
        $this->apply(new ContentType('publication')->field('doi', 'string', group: 'Paper')->group('Paper', onlyWhen: ['kind' => ['Paper']]));
        ContentType::existing('publication')->field('kind', 'enum', choices: ['Paper', 'Note'])->extend(new ExtenderContext('acme-kinds', __DIR__, $this->container, ['acme-reviews', 'acme-kinds']));

        new FieldGroupsPass()->process($this->container);

        self::assertSame(['kind' => ['Paper']], $this->type()->group('Paper')?->onlyWhen);
        self::assertSame('acme-kinds', $this->type()->field('kind')?->owner);
    }

    public function testNumberChoicesMayBeWrittenAsText(): void
    {
        $this->apply(new ContentType('publication')->field('level', 'enum', choices: [1, 2, 3])->field('proof', 'string', group: 'Advanced')->group('Advanced', onlyWhen: ['level' => ['2', 3]]));

        new FieldGroupsPass()->process($this->container);

        self::assertSame(['level' => ['2', 3]], $this->type()->group('Advanced')?->onlyWhen);
    }

    private function publication(): ContentType
    {
        return new ContentType('publication')
            ->field('kind', 'enum', choices: ['Paper', 'Whitepaper', 'Technical note'])
            ->field('title_note', 'string')
            ->field('doi', 'string', group: 'Paper')
            ->field('cover', 'string', group: 'Cover');
    }

    private function type(): ContentTypeDefinition
    {
        $types = $this->parameter(ContentTypeRegistry::PARAMETER);
        self::assertIsArray($types);
        self::assertIsArray($types['publication'] ?? null);

        /** @var array<string, mixed> $data */
        $data = $types['publication'];

        return ContentTypeDefinition::fromArray($data);
    }

    private function assertPassFails(ContentType $extender, string $message): void
    {
        $this->apply($extender);

        try {
            new FieldGroupsPass()->process($this->container);
            self::fail('The pass accepted it.');
        } catch (InvalidArgumentException $e) {
            self::assertStringStartsWith('[acme-reviews] ', $e->getMessage());
            self::assertStringContainsString($message, $e->getMessage());
        }
    }
}
