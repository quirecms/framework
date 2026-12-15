<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Quire\Permission\Permissions;
use Quire\Testing\AdminTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Ctrl K's "set X to Y": the setting by its label or other words, the value from whole words, checked as the page
 * checks it, and nothing guessed.
 */
final class SettingIntentTest extends AdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signIn('admin');
    }

    public function testAValueFromWholeWordsWithTheSameNegation(): void
    {
        self::assertSame(['Set', 'Approve changes', 'on'], $this->parts('set approve changes to need a reviewer\'s approval'));
        self::assertSame('off', $this->ask('set approve changes to don\'t need approval')['value'] ?? null, 'The off label, by its negation.');
        self::assertSame('It’s off already.', $this->ask('set approve changes to don\'t need approval')['denied'] ?? null);
    }

    public function testNumbersInDigitsOnlyAndInTheirRange(): void
    {
        self::assertSame('Can’t set items per page: Enter a whole number.', $this->ask('set items per page to 1e2')['denied'] ?? null);
        self::assertSame('Can’t set items per page: Must be from 1 to 100.', $this->ask('set items per page to 200')['denied'] ?? null);
        self::assertNull($this->ask('set items per page to 20')['denied'] ?? null);

        // "all" where 0 keeps everything
        $all = $this->ask('set revisions to keep to all');
        self::assertSame(['all its versions', null], [$all['value'] ?? null, $all['denied'] ?? null]);
        self::assertSame('Revisions to keep: its last 50 versions → all its versions.', $all['steps'][0] ?? null);
        self::assertSame('Can’t set items per page: Enter a whole number.', $this->ask('set items per page to all')['denied'] ?? null, '"all" only there.');

        // Keeping less says what goes for good
        self::assertStringContainsString('Older versions are deleted the next time each item is saved', implode(' ', $this->ask('set revisions to keep to 10')['steps']));
    }

    public function testNothingIsGuessed(): void
    {
        $setting = $this->ask('set keep to 10');
        self::assertSame('Which setting?', $setting['question']);
        self::assertContains('Revisions to keep', $setting['options']);
        self::assertContains('Keep the audit log', $setting['options']);
        self::assertSame([], $setting['do'], 'Nothing to do yet.');

        $zone = $this->ask('set time zone to argentina');
        self::assertSame('Which one?', $zone['question']);
        self::assertContains('America/Argentina/Cordoba', $zone['options']);
        self::assertSame([], $zone['do']);
        self::assertSame('Europe/Berlin', $this->ask('set time zone to berlin')['value'] ?? null);

        self::assertStringStartsWith('No setting is called “colour of the moon”.', (string) ($this->ask('set colour of the moon to red')['denied'] ?? null));
    }

    public function testWhatsSaidAndWhatsAsked(): void
    {
        self::assertSame('German', $this->ask('set language to german')['value'] ?? null);
        self::assertSame('German', $this->ask('set language to Deutsch')['value'] ?? null);
        self::assertSame('It’s UTC already.', $this->ask('set time zone to UTC')['denied'] ?? null, 'No change offered.');
        $this->setSetting('quire.mail.from', 'news@example.com');
        $none = $this->ask('set email sender to none');
        self::assertSame(['the site\'s title and noreply@ its domain', null], [$none['value'] ?? null, $none['denied'] ?? null], 'Empty, where it may be.');
        self::assertSame('Can’t set site title: It always needs a value.', $this->ask('set site title to none')['denied'] ?? null);
        self::assertStringStartsWith('Can’t set email sender: Enter an e-mail address', (string) ($this->ask('set email sender to bob')['denied'] ?? null));

        // Its values, each done with Enter: only those it isn't
        $choices = $this->ask('set approve changes to');
        self::assertSame(['Set it to', ['on']], [$choices['question'], $choices['options']]);
        self::assertStringContainsString('Say what to set it to', (string) ($this->ask('set language to')['denied'] ?? null));
        self::assertContains('Site title', $this->ask('set')['options'], '"set" alone lists them.');
    }

    public function testLongerTextListsAndJsonOnTheirPage(): void
    {
        foreach (['set security contacts to a@example.com' => 'Security contacts', 'set content checks to {}' => 'Content checks'] as $words => $label) {
            $asked = $this->ask($words);
            self::assertSame($label.' is changed on its page.', $asked['denied'] ?? null, $words);
            self::assertSame([], $asked['do']);
            self::assertSame('Change it on its page', $asked['change']);

            // The link leads to the page where the value is, to it
            $href = (string) $this->client->request('GET', '/admin/find?q='.rawurlencode($words))->filter('.intent-plan form[data-intent-target=doForm] a')->attr('href');
            [$page, $value] = explode('#', $href, 2) + [1 => ''];
            self::assertStringStartsWith('value-', $value, $href);
            self::assertCount(1, $this->client->request('GET', $page)->filter('#'.$value), $href);
        }
    }

    public function testAChoiceIsDoneAtOnce(): void
    {
        $crawler = $this->client->request('GET', '/admin/find?q='.rawurlencode('set approve changes to'));
        $this->client->submit($crawler->selectButton('on')->form());
        self::assertTrue($this->settings()->getBool('quire.content.changes_need_approval'));
    }

    public function testUndoFromTheBarAndUndoingTheUndo(): void
    {
        $this->setSetting('site.title', 'Quire');
        $page = $this->doIt('set site title to Tournament News');
        self::assertSame('Tournament News', $this->settings()->get('site.title'));
        self::assertStringStartsWith('Done: Site title: Quire → Tournament News.', trim($page->filter('form[data-undo]')->text()));
        self::assertSame('value-site-title', $page->filter('form[data-undo]')->attr('data-undo-value'), 'The changed value is focused by its ID, as a redirect followed by fetch loses the fragment.');

        $page = $this->client->submit($page->filter('form[data-undo]')->form());
        self::assertResponseRedirects('/admin/settings#value-site-title', 303);
        $page = $this->client->followRedirect();
        self::assertSame('Quire', $this->settings()->get('site.title'));
        self::assertStringStartsWith('Undone: Site title: Tournament News → Quire.', trim($page->filter('form[data-undo]')->text()));
        self::assertSame('value-site-title', $page->filter('form[data-undo]')->attr('data-undo-value'));

        $this->client->submit($page->filter('form[data-undo]')->form());
        $page = $this->client->followRedirect();
        self::assertSame('Tournament News', $this->settings()->get('site.title'));
        self::assertStringStartsWith('Back as it was: Site title: Quire → Tournament News.', trim($page->filter('form[data-undo]')->text()));
    }

    public function testOnlyTheLatestChangeOfTheSetting(): void
    {
        $page = $this->doIt('set site title to Tournament News');
        $undo = $page->filter('form[data-undo]')->form();
        $this->doIt('set site title to Spring Cup');

        $this->client->submit($undo);
        $this->client->followRedirect();
        self::assertSame('Spring Cup', $this->settings()->get('site.title'));
        self::assertSelectorTextContains('.q-notice--error', 'It couldn’t be undone: it was changed again since.');
    }

    public function testOnlyOnesOwnChangeOfASetting(): void
    {
        $entry = $this->doIt('set site title to Tournament News')->filter('form[data-undo] input[name=entry]')->attr('value');

        // Someone else, who may change settings too
        $this->signIn($this->createUser('Grace', ['admin'], username: 'grace'));
        $this->client->request('POST', '/admin/find/undo', ['_token' => $this->csrfToken('quire_admin_intent'), 'entry' => $entry]);
        self::assertResponseStatusCodeSame(403);

        // Nor any other entry
        $this->client->request('POST', '/admin/find/undo', ['_token' => $this->csrfToken('quire_admin_intent'), 'entry' => $this->assertAudited('user.signed_in')->id]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/find/undo', ['_token' => 'wrong', 'entry' => $entry]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('Tournament News', $this->settings()->get('site.title'));
    }

    public function testUndoingTakesWhatChangingTheSettingTakes(): void
    {
        $permissions = $this->service(Permissions::class);
        $permissions->grant('editor', ['quire.settings.manage']);
        $this->signIn('editor');
        $undo = $this->doIt('set site title to Tournament News')->filter('form[data-undo]')->form();

        $permissions->revoke('editor', ['quire.settings.manage']);
        $this->client->submit($undo);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('Tournament News', $this->settings()->get('site.title'));
    }

    public function testUndoingThatItKeepsMoreAsksFirst(): void
    {
        $this->setSetting('quire.content.revisions_keep', 50);
        $page = $this->doIt('set revisions to keep to all');
        self::assertSame(0, $this->settings()->get('quire.content.revisions_keep'));

        $this->client->submit($page->filter('form[data-undo]')->form());
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#protected-text', 'Older versions are deleted');
        self::assertSame(0, $this->settings()->get('quire.content.revisions_keep'));
    }

    /**
     * Does what the words ask from the bar, and follows to where it leads.
     */
    private function doIt(string $words): Crawler
    {
        $crawler = $this->client->request('GET', '/admin/find?q='.rawurlencode($words));
        $this->client->submit($crawler->selectButton('Do it')->form());
        self::assertResponseRedirects();

        return $this->client->followRedirect();
    }

    /**
     * @return list<string>
     */
    private function parts(string $words): array
    {
        return $this->client->request('GET', '/admin/find?q='.rawurlencode($words))->filter('.intent-part')->each(static fn (Crawler $part): string => trim($part->text()));
    }

    /**
     * What the bar shows for the words.
     *
     * @return array{value?: string, denied?: string, steps: list<string>, question: ?string, options: list<string>, do: list<string>, change: ?string}
     */
    private function ask(string $words): array
    {
        $crawler = $this->client->request('GET', '/admin/find?q='.rawurlencode($words));
        $plan = $crawler->filter('.intent-plan');
        $value = $plan->filter('.intent-part--value');
        $denied = $plan->filter('.intent-denied');
        $question = $plan->filter('.intent-options')->count() > 0 ? $plan->filter('#intent-options-heading') : null;
        $change = $plan->filter('form[data-intent-target=doForm] a');

        return [
            ...$value->count() > 0 ? ['value' => trim($value->text())] : [],
            ...$denied->count() > 0 ? ['denied' => trim($denied->text())] : [],
            'steps' => $plan->filter('.intent-steps li')->each(static fn (Crawler $step): string => trim($step->text())),
            'question' => $question?->text(),
            'options' => $plan->filter('.intent-option')->each(static fn (Crawler $option): string => trim($option->text())),
            'do' => $plan->filter('button:contains("Do it")')->each(static fn (Crawler $button): string => $button->text()),
            'change' => $change->count() > 0 ? trim($change->text()) : null,
        ];
    }
}
