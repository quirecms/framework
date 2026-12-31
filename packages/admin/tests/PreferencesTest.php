<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Quire\Admin\Preferences\AdminPreferences;
use Quire\Testing\AdminTestCase;
use Quire\User\Preference\UserPreferences;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * Each person's preferences of the admin, kept with them, and the keyboard.
 */
final class PreferencesTest extends AdminTestCase
{
    public function testThePreferencesShowAndFollowThePerson(): void
    {
        $editor = $this->signIn('editor');
        $crawler = $this->client->request('GET', '/admin');

        self::assertSame('preferences', $crawler->filter('dialog#preferences')->attr('data-controller'), 'A sheet on every page.');
        self::assertSame('/admin/preferences', $crawler->selectLink('Your preferences')->attr('href'), 'A page of its own without JavaScript.');
        self::assertSame(['Like the site (English)', 'Deutsch', 'English', 'Македонски'], $crawler->filter('dialog select[name=language] option')->each(static fn (Crawler $option): string => $option->text()));
        self::assertSame([null, 'de', 'en', 'mk'], $crawler->filter('dialog select[name=language] option')->each(static fn (Crawler $option): ?string => $option->attr('lang')), 'Each is read out in its own language.');

        // Saved as they're changed, with JavaScript.
        $this->client->request('POST', '/admin/preferences', ['_token' => (string) $crawler->filter('form.prefs input[name=_token]')->attr('value'), 'theme' => 'dark', 'text' => 'lg', 'contrast' => 'high', 'motion' => 'reduce', 'density' => 'compact', 'hood_shown' => '1'], server: ['HTTP_X_QUIRE_REQUEST' => 'fetch']);
        self::assertResponseStatusCodeSame(204);

        $crawler = $this->client->request('GET', '/admin');
        $html = $crawler->filter('html');
        self::assertSame(['dark', 'high', 'lg', 'compact', 'reduce', null], [$html->attr('data-theme'), $html->attr('data-contrast'), $html->attr('data-text'), $html->attr('data-density'), $html->attr('data-motion'), $html->attr('data-hood')]);
        self::assertNotNull($crawler->filter('dialog input[name=theme][value=dark]')->attr('checked'));
        self::assertFalse($this->service(UserPreferences::class)->get($editor, AdminPreferences::HOOD), 'Switched off by the sheet.');

        // Only their own, and what fits.
        $this->client->request('POST', '/admin/preferences', ['_token' => (string) $crawler->filter('form.prefs input[name=_token]')->attr('value'), 'theme' => 'purple', 'back' => '/admin/users']);
        self::assertResponseRedirects('/admin/users', 303);
        self::assertSame('dark', $this->service(UserPreferences::class)->get($editor, AdminPreferences::THEME));
        self::assertSame('system', $this->service(UserPreferences::class)->get($this->createUser('Kim'), AdminPreferences::THEME));
        $this->client->request('POST', '/admin/preferences', ['theme' => 'light']);
        self::assertResponseStatusCodeSame(403, 'Without the form\'s token.');
    }

    public function testTheAdminInTheLanguageEachPersonReadsItIn(): void
    {
        $this->signIn('editor');
        $crawler = $this->client->request('GET', '/admin/preferences');
        $this->client->submit($crawler->filter('form.prefs')->form(['language' => 'de']));
        $crawler = $this->client->followRedirect();

        self::assertSame('de', $crawler->filter('html')->attr('lang'));
        self::assertSelectorTextSame('h1', 'Deine Einstellungen');
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('html[lang=de]', 'The site stays in its own language.');

        $this->client->submit($this->client->request('GET', '/admin/preferences')->filter('form.prefs')->form(['language' => '']));
        self::assertSame('en', $this->client->followRedirect()->filter('html')->attr('lang'));
    }

    public function testThePageIsShortAndFoldsWhatFewChange(): void
    {
        $this->signIn('editor');
        $card = $this->client->request('GET', '/admin/preferences')->filter('.prefs-page');

        self::assertNull($card->filter('.prefs__more')->attr('open'));
        self::assertSame(['Contrast', 'Movement', 'Density'], $card->filter('.prefs__more legend')->each(static fn (Crawler $legend): string => $legend->text()));
        self::assertNotNull($card->filter('select[name=language] ~ button')->attr('hidden'), 'Asked for once another language is chosen.');

        $this->client->submit($card->filter('form.prefs')->form(['density' => 'compact']));
        self::assertNotNull($this->client->followRedirect()->filter('.prefs__more')->attr('open'), 'What\'s chosen in it is found again.');
    }

    public function testThePageOfThePreferencesBelongsToNoSection(): void
    {
        $this->signIn('editor');
        self::assertCount(0, $this->client->request('GET', '/admin/preferences')->filter('.q-rail [aria-current]'));
        self::assertSame('Home', trim($this->client->request('GET', '/admin')->filter('.q-rail [aria-current]')->text()));
    }

    public function testSingleKeyShortcutsCanBeSwitchedOff(): void
    {
        $editor = $this->signIn('editor');
        $this->content('post', 'Chart')->by($editor)->create();
        self::assertCount(1, $this->client->request('GET', '/admin/content/post')->filter('.content-list__keys'), 'Help for editors, not a developer detail.');
        $page = $this->client->request('GET', '/admin/preferences');
        self::assertSame('true', $page->filter('body')->attr('data-shortcuts-single-value'));
        self::assertStringContainsString('Select item', $page->filter('#shortcuts')->text());
        self::assertStringContainsString('Select a range', $page->filter('#shortcuts')->text());
        self::assertStringContainsString('Edit the item', $page->filter('#shortcuts')->text());
        self::assertStringContainsString('press ? anywhere', $page->filter('.prefs__keys')->text());

        $form = $page->filter('form.prefs')->form();
        $keys = $form['single_keys'];
        self::assertInstanceOf(ChoiceFormField::class, $keys);
        $keys->untick();
        $this->client->submit($form);
        self::assertFalse($this->service(UserPreferences::class)->get($editor, AdminPreferences::SINGLE_KEYS));

        $page = $this->client->followRedirect();
        self::assertSame('false', $page->filter('body')->attr('data-shortcuts-single-value'));
        self::assertStringNotContainsString('Select item', $page->filter('#shortcuts')->text(), 'Only what still works.');
        self::assertStringContainsString('Ctrl', $page->filter('#shortcuts')->text());
        self::assertStringNotContainsString('press ?', $page->filter('.prefs__keys')->text());
        self::assertCount(0, $this->client->request('GET', '/admin/content/post')->filter('.content-list__keys'), 'The list doesn\'t name keys that do nothing.');

        $this->client->request('POST', '/admin/preferences', ['_token' => (string) $page->filter('form.prefs input[name=_token]')->attr('value'), 'theme' => 'dark']);
        self::assertFalse($this->service(UserPreferences::class)->get($editor, AdminPreferences::SINGLE_KEYS), 'A form without the switch leaves it.');
    }

    public function testTheAccountMenuLeadsToOnesOwnAccountForThoseWhoMayOpenIt(): void
    {
        $admin = $this->signIn('admin');
        self::assertSame('/admin/users/'.$admin->id, $this->client->request('GET', '/admin')->selectLink('Your profile and password')->attr('href'));

        $this->signIn('editor');
        self::assertCount(0, $this->client->request('GET', '/admin')->selectLink('Your profile and password'));
    }

    public function testTheSwitchesElsewhereAreThePreferencesToo(): void
    {
        $admin = $this->signIn('admin');
        $crawler = $this->client->request('GET', '/admin/content/post');
        self::assertNull($crawler->filter('html')->attr('data-hood'), 'Off until they choose, for admins too.');

        $this->client->submit($crawler->filter('.q-account__hood')->form());
        self::assertTrue($this->service(UserPreferences::class)->get($admin, AdminPreferences::HOOD));
        $crawler = $this->client->followRedirect();
        self::assertSame('on', $crawler->filter('html')->attr('data-hood'));
    }
}
