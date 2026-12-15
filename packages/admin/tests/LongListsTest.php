<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Quire\Admin\Content\Form\CoreWidgets;
use Quire\Admin\Content\Form\FieldControl;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Field\FieldType;
use Quire\Testing\AdminTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A choice among up to about 12 is a select; a longer list is typed into (the combobox controller), with the
 * select still what the form sends, and what shows without a script.
 */
final class LongListsTest extends AdminTestCase
{
    public function testAListOfTwelveIsASelect(): void
    {
        $html = $this->rendered(range(1, 12));

        self::assertCount(1, $html->filter('select#field-pick'));
        self::assertCount(0, $html->filter('[data-controller~="combobox"]'));
    }

    public function testALongerListIsTypedIntoAndStillSendsTheSelect(): void
    {
        $html = $this->rendered(range(1, 13));

        $select = $html->filter('[data-controller~="combobox"] select#field-pick[data-combobox-target="select"]');
        self::assertCount(1, $select, 'The select is inside, the one the form sends.');
        self::assertSame('fields[pick]', $select->attr('name'));
        self::assertCount(14, $select->filter('option'), 'Every choice, and none.');
        $labels = json_decode((string) $html->filter('[data-controller~="combobox"]')->attr('data-combobox-labels-value'), true);
        self::assertIsArray($labels);
        self::assertSame(['Type to choose', 'Remove {value}', 'Removed {value}', 'No match'], [$labels['choose'] ?? null, $labels['remove'] ?? null, $labels['removed'] ?? null, $labels['none'] ?? null]);
    }

    /**
     * @param list<int> $choices
     */
    private function rendered(array $choices): Crawler
    {
        $field = new FieldDefinition('pick', FieldType::Enum, 'core', choices: array_map(static fn (int $n): string => 'Choice '.$n, $choices));

        return new Crawler((string) $this->service(CoreWidgets::class)->render('select', $field, null, new FieldControl('fields[pick]', 'field-pick')));
    }
}
