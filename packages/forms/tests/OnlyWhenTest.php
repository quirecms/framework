<?php

declare(strict_types=1);

namespace Quire\Forms\Tests;

use Psr\Cache\CacheItemPoolInterface;
use Quire\Forms\Internal\FormDefinition;
use Quire\Forms\Internal\Forms;
use Quire\Forms\Internal\FormValidator;
use Quire\Schema\SchemaIds;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A field asked only when another has certain values: required then, and otherwise neither checked nor
 * kept, whatever was sent for it. The fixture's "pilot" form declares it before the field it depends on.
 */
final class OnlyWhenTest extends ExtensionTestCase
{
    use ClockSensitiveTrait;

    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-fixture-pages', 'quire-forms', 'quire-fixture-forms'];

    private MockClock $clock;

    private string $page;

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->service(CacheItemPoolInterface::class)->clear();
        $clock = self::mockTime(new \DateTimeImmutable('2026-12-09 10:00:00+00:00'));
        \assert($clock instanceof MockClock);
        $this->clock = $clock;
        $this->page = '/'.ltrim($this->content('page', 'Pilot')->body('[[form name=pilot]]')->published()->create()->path, '/');
    }

    public function testThePageSaysWhenTheFieldIsAsked(): void
    {
        $crawler = $this->client->request('GET', $this->page);

        self::assertResponseIsSuccessful();
        self::assertSame('You are (required for Pilot)', $crawler->filter('label[for="form-pilot-role"], legend')->reduce(static fn (Crawler $n): bool => str_starts_with($n->text(), 'You are'))->first()->text());
        self::assertStringContainsString('(only for Pilot)', $crawler->filter('form#form-pilot')->text());
        self::assertNull($crawler->filter('#form-pilot-role')->attr('required'), 'Not required by the browser: it may not be asked.');
    }

    public function testWhenItsAskedItsRequired(): void
    {
        $crawler = $this->send(['email' => 'ada@example.test', 'topic' => 'Pilot', 'role' => '']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['Fill in this field.'], $crawler->filter('.quire-form__error')->each(static fn (Crawler $e): string => $e->text()));
        self::assertSame(0, $this->submissions());
    }

    public function testWhenItsAskedItsKept(): void
    {
        $this->send(['email' => 'ada@example.test', 'topic' => 'Pilot', 'role' => 'An integrator', 'note' => 'Line 3']);

        self::assertResponseRedirects();
        self::assertSame(['email' => 'ada@example.test', 'role' => 'An integrator', 'note' => 'Line 3', 'topic' => 'Pilot'], $this->kept());
    }

    public function testWhenItsNotAskedWhatWasSentIsDropped(): void
    {
        $this->send(['email' => 'ada@example.test', 'topic' => 'Other', 'role' => 'not even a choice', 'note' => 'Line 3']);

        self::assertResponseRedirects('', message: 'Not checked either: a value no choice has is no error.');
        self::assertSame(['email' => 'ada@example.test', 'topic' => 'Other'], $this->kept());
    }

    public function testAFieldItDependsOnThatDoesntPassDecidesNothing(): void
    {
        $crawler = $this->send(['email' => 'ada@example.test', 'topic' => 'Nope', 'role' => '']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['Choose from the options.'], $crawler->filter('.quire-form__error')->each(static fn (Crawler $e): string => $e->text()), 'Only the topic is wrong.');

        $result = $this->service(FormValidator::class)->check($this->form(), ['email' => 'ada@example.test', 'topic' => 'Nope', 'role' => 'A plant']);
        self::assertSame(['topic'], array_keys($result['errors']));
        self::assertSame([SchemaIds::field('form', 'pilot', 'email')], array_keys($result['values']), 'Nothing of the role is kept.');
        self::assertSame('A plant', $result['entered']['role'], 'Shown again as sent, so fixing the topic doesn\'t lose it.');
        self::assertSame(['email', 'role', 'note', 'topic'], array_keys($result['entered']), 'In the form\'s order.');
    }

    public function testADefinitionKeptBeforeConditionsExistedReadsAsBefore(): void
    {
        $form = Forms::definition(['name' => 'old', 'label' => 'Old', 'fields' => [
            ['id' => 'a', 'name' => 'topic', 'type' => 'enum', 'choices' => ['A'], 'required' => true, 'privacy' => ['category' => 'none', 'retention_days' => 30]],
            ['id' => 'b', 'name' => 'role', 'type' => 'string', 'required' => true, 'privacy' => ['category' => 'none', 'retention_days' => 30]],
        ]]);

        self::assertNull($form->fields[1]->onlyWhen);
        $result = $this->service(FormValidator::class)->check($form, ['topic' => 'A', 'role' => '']);
        self::assertSame(['role'], array_keys($result['errors']), 'Required always, as it was declared.');
    }

    private function form(): FormDefinition
    {
        $form = $this->service(Forms::class)->get('pilot');
        \assert($form instanceof FormDefinition);

        return $form;
    }

    private function submissions(): int
    {
        $count = $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_submission');
        \assert(\is_int($count));

        return $count;
    }

    /**
     * @return array<string, mixed> What was kept, by field name
     */
    private function kept(): array
    {
        $json = $this->connection()->fetchOne('SELECT "values" FROM quire.forms_submission');
        self::assertIsString($json);
        $values = json_decode($json, true);
        self::assertIsArray($values);
        $names = [];
        foreach ($this->form()->fields as $field) {
            if (\array_key_exists($field->id, $values)) {
                $names[$field->name()] = $values[$field->id];
            }
        }
        self::assertCount(\count($values), $names, 'Nothing kept under a field the form doesn\'t have.');

        return $names;
    }

    /**
     * @param array<string, string> $fields
     */
    private function send(array $fields): Crawler
    {
        $token = (string) $this->client->request('GET', $this->page)->filter('form#form-pilot input[name="token"]')->attr('value');
        $this->clock->modify('+5 seconds');

        return $this->client->request('POST', '/forms/pilot', ['token' => $token, 'back' => $this->page, 'website' => '', 'fields' => $fields], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
    }
}
