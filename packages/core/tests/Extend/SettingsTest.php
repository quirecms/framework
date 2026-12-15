<?php

declare(strict_types=1);

namespace Quire\Tests\Extend;

use Quire\Extend\ExtenderContext;
use Quire\Extend\Settings;
use Quire\Settings\SettingDefinition;
use Quire\Settings\SettingsSchema;
use Quire\Settings\SettingType;

final class SettingsTest extends ExtenderTestCase
{
    public function testDefinesSettings(): void
    {
        $this->apply(new Settings()
            ->define('acme-reviews.per_page', 'int', 20, label: 'Reviews per page', help: 'How many…', group: 'display')
            ->define('acme-reviews.sort', SettingType::Enum, 'newest', choices: ['newest', 'oldest'])
            ->define('acme-reviews.api_key', 'string', null, nullable: true, sensitive: true));

        $schema = $this->schema();

        self::assertSame(['acme-reviews.api_key', 'acme-reviews.per_page', 'acme-reviews.sort'], array_keys($schema->all()));
        $perPage = $schema->get('acme-reviews.per_page');
        self::assertSame(SettingType::Int, $perPage->type);
        self::assertSame(20, $perPage->default);
        self::assertSame('acme-reviews', $perPage->owner);
        self::assertSame('Reviews per page', $perPage->label);
        self::assertSame('display', $perPage->group);
        self::assertSame(['newest', 'oldest'], $schema->get('acme-reviews.sort')->choices);
        self::assertTrue($schema->get('acme-reviews.api_key')->sensitive);
        self::assertSame('QUIRE_SETTING__ACME_REVIEWS__PER_PAGE', $perPage->environmentVariable());
    }

    public function testSettingsReadAsSentences(): void
    {
        $this->apply(new Settings()
            ->define('acme-reviews.units', 'enum', 'metric', choices: ['metric', 'imperial'], phrase: 'Quantities are shown in {value} units.', valueLabels: ['metric' => 'metric', 'imperial' => 'imperial'])
            ->define('acme-reviews.moderate', 'bool', true, phrase: 'Reviews {value} before they show.', valueLabels: ['on' => 'wait for a moderator', 'off' => 'don\'t wait']));

        $moderate = $this->schema()->get('acme-reviews.moderate');
        self::assertSame('Reviews {value} before they show.', $moderate->phrase);
        self::assertSame(['wait for a moderator', 'don\'t wait'], [$moderate->valueLabel(true), $moderate->valueLabel(false)]);
        self::assertSame('imperial', $this->schema()->get('acme-reviews.units')->valueLabel('imperial'));
        self::assertNull($this->schema()->get('acme-reviews.units')->valueLabel(12));
    }

    public function testSettingsSayWhatTheyCanBeSetTo(): void
    {
        $this->apply(new Settings()
            ->define('acme-reviews.per_page', 'int', 20, min: 1, max: 100)
            ->define('acme-reviews.keep', 'int', 30, min: 0)
            ->define('acme-reviews.weight', 'float', 0.5, max: 1.5)
            ->define('acme-reviews.from', 'string', '', format: 'sender')
            ->define('acme-reviews.to', 'string', null, nullable: true, format: 'email')
            ->define('acme-reviews.terms', 'string', 'https://example.com', format: 'url')
            ->define('acme-reviews.sort', 'enum', 'newest', choices: ['newest', 'oldest'])
            ->define('acme-reviews.since', 'int', 7, onlyWhen: ['acme-reviews.sort' => ['newest'], 'acme-reviews.to' => null]));

        $refusal = fn (string $key, mixed $value): ?string => $this->schema()->get('acme-reviews.'.$key)->refusal($value);
        self::assertSame([null, null, 'expected a number from 1 to 100, got 0.', 'expected a number from 1 to 100, got 101.'], array_map(static fn (int $value): ?string => $refusal('per_page', $value), [1, 100, 0, 101]));
        self::assertSame([null, 'expected 0 or more, got -1.'], [$refusal('keep', 0), $refusal('keep', -1)]);
        self::assertSame([null, 'expected 1.5 or less, got 1.6.'], [$refusal('weight', 1), $refusal('weight', 1.6)]);
        self::assertSame('expected an integer, got string.', $refusal('per_page', '20'), 'Its type first.');
        self::assertNull($this->schema()->get('acme-reviews.per_page')->validate(500), 'One stored before stays in force.');

        self::assertSame([null, null, null], [$refusal('from', 'News <news@example.com>'), $refusal('from', 'news@example.com'), $refusal('from', '')]);
        self::assertStringStartsWith('Use an email address', (string) $refusal('from', 'News'));
        self::assertSame([null, null], [$refusal('to', 'news@example.com'), $refusal('to', null)]);
        self::assertStringStartsWith('Use an email address', (string) $refusal('to', 'News <news@example.com>'));
        self::assertStringStartsWith('Use an email address', (string) $refusal('to', ''), 'Not set is null there.');
        self::assertNull($refusal('terms', 'http://example.com/terms?a=1'));

        foreach (['/terms', 'javascript:alert(1)', 'ftp://example.com', 'javascript://example.com/%0Aalert(1)', ''] as $address) {
            self::assertStringStartsWith('Use a web address', (string) $refusal('terms', $address), $address);
        }

        self::assertSame(['acme-reviews.sort' => ['newest'], 'acme-reviews.to' => null], $this->schema()->get('acme-reviews.since')->onlyWhen);
    }

    public function testLoweringASettingThatDeletesForGood(): void
    {
        $this->apply(new Settings()
            ->define('acme-reviews.keep', 'int', 30, phrase: 'Reviews are kept {value, plural, one {[for # day]} other {[for # days]}}.', min: 0, lowering: 'Older reviews are deleted.', unlimited: 'Reviews are kept [forever].')
            ->define('acme-reviews.drafts', 'int', 5, lowering: 'Older drafts are deleted.')
            ->define('acme-reviews.per_page', 'int', 20)
            ->define('acme-reviews.to', 'string', '', phrase: 'Reviews go to {value}.', valueLabels: ['' => 'nobody']));

        $lowers = fn (string $key, mixed $from, mixed $to): bool => $this->schema()->get('acme-reviews.'.$key)->lowers($from, $to);
        self::assertSame([true, false, false], [$lowers('keep', 30, 29), $lowers('keep', 30, 30), $lowers('keep', 30, 31)]);
        self::assertSame([true, false], [$lowers('keep', 0, 500), $lowers('keep', 30, 0)], '0 is no limit.');
        self::assertSame([true, false], [$lowers('drafts', 5, 0), $lowers('drafts', 0, 5)], '0 is the lowest where it isn\'t.');
        self::assertSame([false, false], [$lowers('per_page', 20, 10), $lowers('keep', 30, '10')]);
        self::assertSame(['nobody', 'nobody', null], array_map($this->schema()->get('acme-reviews.to')->valueLabel(...), ['', null, 'a@example.com']));
        self::assertSame(['acme-reviews.drafts', 'acme-reviews.keep', 'acme-reviews.per_page', 'acme-reviews.to'], array_keys($this->schema()->all()));
        self::assertLessThan($this->schema()->position('acme-reviews.drafts'), $this->schema()->position('acme-reviews.keep'), 'In the order they\'re declared.');

        $this->assertExtenderFails(new Settings()->define('acme-reviews.weight', 'float', 1.5, lowering: 'Deleted.'), 'Only "int" settings that aren\'t sensitive say what lowering them deletes');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.days', 'int', 5, min: 1, unlimited: 'Kept [forever].'), 'It says what 0 means, but can\'t be 0.');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.days', 'int', 5, unlimited: 'Kept forever.'), 'marks the part that says the value with square brackets');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.days', 'int', 5, phrase: '{value, plural, one {# day} other {# days}}'), 'The phrase says where the value goes with {value}');
    }

    public function testOtherWordsThatFindASetting(): void
    {
        $this->apply(new Settings()
            ->define('acme-reviews.hidden', 'bool', false, label: 'Hide reviews', synonyms: ['noindex', ' hide my reviews from google ', 'noindex'])
            ->define('acme-reviews.per_page', 'int', 20));

        self::assertSame(['noindex', 'hide my reviews from google'], $this->schema()->get('acme-reviews.hidden')->synonyms, 'Trimmed, each once.');
        self::assertSame([], $this->schema()->get('acme-reviews.per_page')->synonyms);

        // As compiled by a version without them: none
        $stored = $this->schema()->get('acme-reviews.hidden')->toArray();
        unset($stored['synonyms']);
        self::assertSame([], SettingDefinition::fromArray($stored)->synonyms);

        $this->assertExtenderFails(new Settings()->define('acme-reviews.sort', 'bool', true, synonyms: ['order', '']), 'Synonyms are words or phrases, none of them empty');
    }

    public function testRangesFormatsAndDependenciesThatCantBe(): void
    {
        $this->assertExtenderFails(new Settings()->define('acme-reviews.sort', 'string', 'a', min: 1), 'Only "int" and "float" settings have a lowest and a highest value.');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.per_page', 'int', 5, min: 10, max: 1), 'The lowest value, 10, is above the highest, 1.');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.per_page', 'int', 0, min: 1), 'The default value doesn\'t fit the setting: expected 1 or more, got 0.');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.to', 'string', 'nobody', format: 'email'), 'The default value doesn\'t fit the setting: Use an email address');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.to', 'string', '', format: 'phone'), 'Unknown format "phone". Use one of: email, sender, url.');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.to', 'list', [], format: 'email'), 'Only "string" settings have a format.');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.since', 'int', 7, onlyWhen: ['acme-reviews.sort' => ['newest']]), 'It depends on "acme-reviews.sort", which isn\'t a setting of yours declared before it.');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.sort', 'enum', 'newest', choices: ['newest'])->define('acme-reviews.since', 'int', 7, onlyWhen: ['acme-reviews.sort' => ['best']]), 'It depends on "acme-reviews.sort" being "best", which it can\'t be: expected one of "newest".');
    }

    public function testASettingDependsOnlyOnItsOwnersSettings(): void
    {
        new Settings()->define('site.tagline', 'string', '')->extend(new ExtenderContext(ExtenderContext::CORE, __DIR__, $this->container, []));

        $this->assertExtenderFails(new Settings()->define('acme-reviews.since', 'int', 7, onlyWhen: ['site.tagline' => null]), 'It depends on "site.tagline", which isn\'t a setting of yours');
    }

    public function testCoreAndSitePrefixes(): void
    {
        new Settings()->define('site.tagline', 'string', '')
            ->extend(new ExtenderContext(ExtenderContext::CORE, __DIR__, $this->container, []));
        new Settings()->define('custom.footer', 'string', '')
            ->extend(new ExtenderContext(ExtenderContext::SITE, __DIR__, $this->container, []));

        self::assertSame(['custom.footer', 'site.tagline'], array_keys($this->schema()->all()));
    }

    public function testInvalidDeclarations(): void
    {
        $this->assertExtenderFails(new Settings()->define('acme-reviews.x', 'number', 1), 'Unknown type "number". Use one of: string, bool, int, float, enum, list, json.');
        $this->assertExtenderFails(new Settings()->define('acme-reviews', 'int', 1), 'Keys are lowercase words separated by dots');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.Per_Page', 'int', 1), 'Keys are lowercase words separated by dots');
        $this->assertExtenderFails(new Settings()->define('site.title', 'string', ''), 'Keys declared here must start with "acme-reviews."');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.sort', 'enum', 'a'), 'Settings of type "enum" need a list of choices.');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.sort', 'string', 'a', choices: ['a']), 'Choices only apply to settings of type "enum".');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.per_page', 'int', '20'), 'The default value doesn\'t fit the setting: expected an integer.');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.api_key', 'string', null), 'can\'t be empty (null)');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.api_key', 'string', '', sensitive: true, exposed: true), 'Sensitive settings can\'t be exposed to templates.');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.units', 'string', 'metric', phrase: 'Quantities are metric.'), 'The phrase says where the value goes with {value}');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.units', 'string', 'metric', valueLabels: ['metric' => 'metric']), 'Only "enum" and "bool" settings have labels for their values, and "string" ones for "", when they\'re empty.');
        $this->assertExtenderFails(new Settings()->define('acme-reviews.on', 'bool', true, valueLabels: ['yes' => 'shown']), 'Labels are for the values on, off.');
    }

    public function testExposedSettingsAndThemeSettings(): void
    {
        $this->apply(new Settings()->define('acme-reviews.footer', 'string', '', exposed: true)->define('acme-reviews.limit', 'int', 5));
        new Settings()->define('theme.acme-dark.accent', 'string', 'navy')
            ->extend(new ExtenderContext('acme-dark', __DIR__, $this->container, [], theme: true));

        self::assertTrue($this->schema()->get('acme-reviews.footer')->exposed);
        self::assertFalse($this->schema()->get('acme-reviews.limit')->exposed);
        self::assertTrue($this->schema()->get('theme.acme-dark.accent')->exposed, 'A theme\'s settings are for its templates.');

        $this->expectExceptionMessageIsOrContains('Keys declared here must start with "theme.acme-dark."');
        new Settings()->define('acme-dark.accent', 'string', '')
            ->extend(new ExtenderContext('acme-dark', __DIR__, $this->container, [], theme: true));
    }

    public function testDuplicateKeysAreRejected(): void
    {
        $this->apply(new Settings()->define('acme-reviews.per_page', 'int', 20));

        $this->assertExtenderFails(new Settings()->define('acme-reviews.per_page', 'int', 10), 'The setting is already declared by "acme-reviews".');
    }

    private function schema(): SettingsSchema
    {
        /** @var array<string, array<string, mixed>> $definitions */
        $definitions = $this->container->getParameterBag()->all()[SettingsSchema::PARAMETER];

        return new SettingsSchema($definitions);
    }
}
