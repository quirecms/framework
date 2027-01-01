<?php

declare(strict_types=1);

namespace App\Tests\Acceptance;

use Quire\Admin\Site\SettingHomes;
use Quire\Forms\Internal\Admin\SubmissionsController;
use Quire\Newsletter\Internal\Admin\NewsletterController;
use Quire\Permission\Permissions;
use Quire\Permission\StrictGrants;
use Quire\Settings\SettingDefinition;
use Quire\Settings\SettingsSchema;
use Quire\Settings\SettingType;
use Quire\Testing\AdminTestCase;
use Quire\Testing\TestInstallation;
use Quire\Theme\Themes;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Whoever may change a setting finds it in one place: on its feature's page, or in General.
 */
final class SettingHomesTest extends AdminTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-forms', 'quire-media', 'quire-seo', 'quire-search', 'quire-privacy', 'quire-analytics', 'quire-newsletter', 'quire-fixture-hello', 'quire-fixture-recipes'];

    #[\Override]
    protected static ?string $theme = 'quire-theme-default';

    /** With pages of their own: Look, Roles */
    private const array ELSEWHERE = [Themes::SETTING, Permissions::SETTING, Permissions::ROLES_SETTING, StrictGrants::CONTACT];

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testEverySettingIsInOnePlaceForWhoMayChangeIt(): void
    {
        $this->signIn('admin');
        $without = $this->homes();
        self::assertSame(['/admin/settings'], $without['quire-newsletter.per_minute'], 'Its page takes a protected permission they don\'t have.');
        $general = $this->client->request('GET', '/admin/settings');
        self::assertStringContainsString('Newsletter', $general->filter('#part-others')->text());

        $this->service(Permissions::class)->grant('admin', [NewsletterController::ABILITY]);
        $this->signIn('admin');
        $with = $this->homes();
        self::assertSame(['/admin/newsletter'], $with['quire-newsletter.per_minute']);
        self::assertSame(['/admin/forms'], $with['quire-forms.notify_to']);
        self::assertSame(['/admin/search-engines'], $with['quire-seo.robots_rules']);
        self::assertSame(['/admin/settings'], $with['theme.quire-theme-default.accent']);
    }

    public function testGeneralHasTheSitesOwnThenFolds(): void
    {
        $this->signIn('admin');
        $general = $this->client->request('GET', '/admin/settings');

        self::assertSame(['Name', 'Time and homepage', 'Contact'], $general->filter('#general section.settings-doc__part h3')->each(static fn (Crawler $h): string => $h->text()));
        self::assertSame(['Security contacts', 'From the Default theme', 'Other extensions'], $general->filter('#general details.settings-doc__part h3')->each(static fn (Crawler $h): string => $h->text()));
        self::assertSame(['Content', 'Addresses', 'Accounts', 'Storage'], $general->filter('#more h3')->each(static fn (Crawler $h): string => $h->text()));
        self::assertNull($general->filter('#part-others')->attr('open'), 'Folded.');
        self::assertStringContainsString('If there\'s no page you can open, they\'re under “Other extensions”.', $general->filter('.site-overview > p.q-meta')->text(), 'The footnote says where they are.');
    }

    public function testTheSitesOwnSettingsAreNoExtensions(): void
    {
        $part = fn (string $owner, ?string $group): string => $this->service(SettingHomes::class)->part(new SettingDefinition('custom.budget', SettingType::Int, 5, $owner, group: $group));

        self::assertSame([SettingHomes::OWN, 'group.content'], [$part('site', null), $part('site', 'content')], 'In the group it names, or by themselves.');
        self::assertSame(['group.security', 'group.own'], [$part('site', 'security'), $part('site', 'own')], 'A group named like a part of General\'s own is still its own.');
        self::assertSame(SettingHomes::OTHERS, $part('quire-fixture-hello', 'content'), 'An extension\'s aren\'t mixed in with the site\'s.');
        self::assertSame('theme.quire-theme-default', $part('quire-theme-default', 'appearance'));
    }

    public function testASettingIsChangedOnItsFeaturesPage(): void
    {
        $this->signIn('admin');
        $page = $this->client->request('GET', '/admin/forms');
        self::assertSame('Settings as a form (Forms)', $page->filter('.settings-card h2')->text());

        $this->client->submit($page->filter('#edit-setting-quire-forms-notify_to')->selectButton('Save')->form(['settings[quire-forms.notify_to]' => 'office@example.com']));
        self::assertResponseRedirects('/admin/forms', 303);
        self::assertSame('office@example.com', $this->settings()->get('quire-forms.notify_to'));
    }

    public function testTheFeaturesPermissionAloneChangesNoSettings(): void
    {
        $this->service(Permissions::class)->grant('editor', [SubmissionsController::ABILITY]);
        $this->signIn('editor');
        $page = $this->client->request('GET', '/admin/forms');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('.settings-card'));

        foreach (['/admin/search-engines', '/admin/site/quire-media', '/admin/settings/quire-forms'] as $refused) {
            $this->client->request('GET', $refused);
            self::assertResponseStatusCodeSame(403, $refused);
        }

        $this->client->request('POST', '/admin/settings/quire-forms', ['settings' => ['quire-forms.notify_to' => 'me@example.com']]);
        self::assertResponseStatusCodeSame(403);
        self::assertNotSame('me@example.com', $this->settings()->get('quire-forms.notify_to'));
    }

    public function testOnlyExtensionsThatAskForAPageHaveOne(): void
    {
        $this->signIn('admin');
        self::assertSame('Media', $this->client->request('GET', '/admin/site/quire-media')->filter('h1')->text());

        // Its own screen, none asked for, and no such extension
        foreach (['quire-forms', 'quire-seo', 'quire-fixture-hello', 'acme-nothing'] as $extension) {
            $this->client->request('GET', '/admin/site/'.$extension);
            self::assertResponseStatusCodeSame(404, $extension);
        }
    }

    /**
     * The pages each setting is on, for who's signed in. Asserts that it's one.
     *
     * @return array<string, list<string>>
     */
    private function homes(): array
    {
        // General is further down the Overview
        $pages = array_unique($this->client->request('GET', '/admin/settings')->filter('nav.q-site__nav a')->each(static fn (Crawler $a): string => explode('#', (string) $a->attr('href'))[0]));
        $values = [];

        foreach ($pages as $page) {
            foreach ($this->client->request('GET', $page)->filter('.settings-doc__value[id]')->each(static fn (Crawler $value): string => (string) $value->attr('id')) as $id) {
                $values[$id][] = $page;
            }
        }

        $homes = [];

        foreach ($this->service(SettingsSchema::class)->all() as $key => $definition) {
            if (!\in_array($key, self::ELSEWHERE, true) && $this->settings()->applies($key)) {
                $homes[$key] = $values['value-'.str_replace('.', '-', $key)] ?? [];
                self::assertCount(1, $homes[$key], $key.' ('.$definition->owner.')');
            }
        }

        return $homes;
    }
}
