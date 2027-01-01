<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Quire\Content\Check\ContentChecker;
use Quire\Content\Command\CreateContent;
use Quire\Content\ContentWriter;
use Quire\Content\Status;
use Quire\Extension\ExtensionManager;
use Quire\Extension\ExtensionManifest;
use Quire\Extension\ExtensionPurgerInterface;
use Quire\Extension\ExtensionSwitcher;
use Quire\Extension\InstalledExtensions;
use Quire\Extension\Rebuild\AppRebuilderInterface;
use Quire\Extension\Rebuild\RebuildFailedException;
use Quire\Extension\State\ExtensionStateStoreInterface;
use Quire\Mail\Internal\Transports;
use Quire\Permission\Permissions;
use Quire\Testing\AdminTestCase;
use Quire\User\Mail\MailSetup;
use Quire\User\Mail\UserMailer;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Site management in the admin: settings, themes and extensions, for administrators only.
 */
final class SiteTest extends AdminTestCase
{
    public function testOnlyAdministratorsManageTheSite(): void
    {
        $this->signIn('editor');

        foreach (['/admin/settings', '/admin/themes', '/admin/extensions', '/admin/extensions/quire-admin/disable'] as $page) {
            $this->client->request('GET', $page);
            self::assertResponseStatusCodeSame(403, $page);
        }

        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(0, $crawler->filter('nav a[href="/admin/settings"]'), 'Not in the menu either.');
    }

    public function testTheSettingsReadAsADocument(): void
    {
        $this->signIn('admin');
        $this->settings()->set('site.title', 'Tournament News');
        $this->settings()->set('quire.content.changes_need_approval', true);
        $crawler = $this->client->request('GET', '/admin/settings');

        self::assertSelectorTextSame('h1', 'Overview');
        self::assertSame('/admin/find?q=set', $crawler->filter('.site-find')->attr('href'), 'One search: the bar, for settings.');
        self::assertSame('Settings of a feature, e.g. forms or privacy, are on that feature\'s page. The search at the top finds every setting.', $crawler->filter('.site-overview > p.q-meta')->text(), 'Without "Other extensions" on the page.');
        self::assertSame('Tournament News', $crawler->filter('#value-site-title .settings-doc__said')->text(), 'The mark is on the value\'s words, the full stop after them.');
        self::assertSame('page', $crawler->filter('.q-site__nav a')->first()->attr('aria-current'));
        $part = fn (string $id): string => $this->readable($crawler->filter('#general section[aria-labelledby=part-'.$id.'], #more section[aria-labelledby=part-'.$id.']')->filter('.settings-doc__text'));
        self::assertSame(['Name', 'Time and homepage', 'Contact', 'Security contacts'], $crawler->filter('#general h3')->each(static fn (Crawler $h): string => $h->text()));
        self::assertSame('This site is called Tournament News. It\'s described as not set. It\'s written in English. When a page without an image of its own is shared, it shows not set.', $part('name'));
        self::assertSame('It\'s in the UTC time zone. Its homepage shows an edition of the newest content. The homepage\'s list is of posts.', $part('time'), 'The homepage\'s page only when it shows one.');
        self::assertSame('1 not set', $crawler->filter('details#part-security summary span')->text(), 'Folded, with what\'s in it; the policy only with a contact.');
        self::assertStringStartsWith('Changes to live content need a reviewer\'s approval before they go live. Checks of content before it\'s published: each at its default level.', $part('group-content'));
        self::assertNull($crawler->filter('details#more')->attr('open'), 'Folded.');
        self::assertSame('not changed', $crawler->filter('details#more details#part-group-permalinks summary span')->text());
        self::assertSame('Changed from the defaults 2', $crawler->filter('details#changed summary')->text());
        self::assertCount(2, $crawler->filter('.settings-doc__value--changed'), 'What differs from the defaults stands out.');
        self::assertSame(['Site title: Quire → Tournament News', 'Approve changes: off → on'], $crawler->filter('.settings-changed div')->each(fn (Crawler $d): string => $d->filter('dt')->text().': '.$this->readable($d->filter('dd'))));

        // Each value opens its own small form, and comes back to the document.
        $edit = $crawler->filter('#edit-setting-site-title');
        self::assertSame('edit-setting-site-title', $crawler->filter('button[popovertarget="edit-setting-site-title"]')->attr('popovertarget'));
        $this->client->submit($edit->selectButton('Save')->form(['settings[site.title]' => 'Spring Cup']));
        self::assertResponseRedirects('/admin/settings', 303);
        self::assertSame('Spring Cup', $this->settings()->get('site.title'));
        self::assertTrue($this->settings()->get('quire.content.changes_need_approval'), 'Only that setting.');

        // One in a fold comes back to itself, so the fold opens.
        $this->client->submit($crawler->filter('#edit-setting-quire-content-per_page')->selectButton('Save')->form(['settings[quire.content.per_page]' => '20']));
        self::assertResponseRedirects('/admin/settings#value-quire-content-per_page', 303);
        $this->settings()->restoreDefault('quire.content.per_page');

        // Into a file and back, after looking at every difference.
        $this->client->request('GET', '/admin/settings/export');
        $file = (string) $this->client->getResponse()->getContent();
        self::assertSame("quire.content.changes_need_approval: true\nsite.title: 'Spring Cup'\n", $file);
        $this->settings()->set('site.title', 'Other');
        $crawler = $this->client->request('GET', '/admin/settings');
        $this->client->request('POST', '/admin/settings/import', ['_token' => (string) $crawler->filter('.settings-move__import input[name=_token]')->attr('value'), 'content' => $file."acme.unknown: 1\n"]);
        self::assertSelectorTextSame('caption', '1 setting would change');
        self::assertSame(['Site title', 'Other', 'Spring Cup'], $this->client->getCrawler()->filter('tbody tr')->first()->filter('th, td')->each(static fn (Crawler $cell): string => $cell->text()));
        self::assertSelectorTextContains('.q-help', 'acme.unknown');
        self::assertSame('Other', $this->settings()->get('site.title'), 'Not yet.');
        $this->client->submit($this->client->getCrawler()->selectButton('Change them')->form());
        self::assertSame('Spring Cup', $this->settings()->get('site.title'));

        // Back to the defaults, all at once.
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--success', '1 setting changed.');
        $this->client->submit($crawler->selectButton('Back to the defaults…')->form());
        self::assertSame(['Quire', false], [$this->settings()->get('site.title'), $this->settings()->get('quire.content.changes_need_approval')]);
    }

    public function testTheHomepagesPageReadsAsItsTitle(): void
    {
        $this->signIn('admin');
        $writer = $this->service(ContentWriter::class);
        $page = $writer->create(new CreateContent('page', 'Welcome to the cup'));
        $this->settings()->set('site.homepage', 'page');
        $this->settings()->set('site.homepage_page', $page->id);
        $said = fn (): string => $this->readable($this->client->request('GET', '/admin/settings')->filter('#general section[aria-labelledby=part-time] .settings-doc__text'));

        self::assertStringContainsString('Its homepage shows the page “Welcome to the cup”.', $said(), 'A draft, for who may see drafts.');
        $this->service(Permissions::class)->grant('member', ['quire.admin.access', 'quire.settings.manage']);
        $this->signIn('member');
        self::assertStringContainsString('Its homepage shows a page that isn\'t published.', $said());
        $page = $writer->transition($page->id, $page->version, Status::PUBLISH);
        self::assertStringContainsString('Its homepage shows the page “Welcome to the cup”.', $said());

        $this->settings()->set('site.homepage_page', $page->path);
        self::assertStringContainsString('Its homepage shows the page “Welcome to the cup”.', $said(), 'Set by its path too.');
        $this->settings()->set('site.homepage_page', $page->id);
        $writer->trash($page->id, $page->version);
        self::assertStringContainsString('Its homepage shows a page that no longer exists.', $said());
    }

    public function testTheHomepagesPageIsChosenByTitleAndSavedAsItsId(): void
    {
        $this->signIn('admin');
        $this->content('page', 'Venues')->slug('venues')->published()->create();
        $results = $this->content('page', 'Results')->published(new \DateTimeImmutable('-1 day'))->create();
        $this->content('page', 'Plans')->create();
        $this->settings()->set('site.homepage', 'page');
        // As the console sets it: by its path
        $this->settings()->set('site.homepage_page', 'venues');
        $crawler = $this->client->request('GET', '/admin/settings');

        $said = $this->readable($crawler->filter('#general section[aria-labelledby=part-time] .settings-doc__text'));
        self::assertStringContainsString('Its homepage shows the page “Venues”.', $said, 'One sentence.');
        self::assertStringNotContainsString('The homepage\'s page is', $said);
        $select = $crawler->filter('#edit-setting-site-homepage_page select#setting-site-homepage_page');
        self::assertSame(['—', 'Venues', 'Results'], $select->filter('option')->each(static fn (Crawler $o): string => $o->text()), 'Published pages only, by title; a draft never.');
        self::assertSame('venues', $select->filter('option[selected]')->attr('value'), 'The value set by its path stays as it is until another page is chosen.');
        self::assertSame('/admin/content-search?types=page&published=1', $select->closest('[data-controller~="combobox"]')?->attr('data-combobox-url-value'), 'Typed into: published pages are searched.');

        $form = $crawler->filter('#edit-setting-site-homepage_page form')->form();
        $field = $form['settings[site.homepage_page]'];
        \assert($field instanceof ChoiceFormField);
        $field->select($results->id);
        $this->client->submit($form);

        self::assertSame($results->id, $this->settings()->get('site.homepage_page'));
        self::assertStringContainsString('Its homepage shows the page “Results”.', $this->readable($this->client->request('GET', '/admin/settings')->filter('#general section[aria-labelledby=part-time] .settings-doc__text')));
    }

    public function testTheSecurityPolicyReadsOnceThereIsAContact(): void
    {
        $this->signIn('admin');
        $this->settings()->set('site.security_contacts', ['mailto:security@example.com']);
        $this->settings()->set('site.security_policy', '/security');
        $crawler = $this->client->request('GET', '/admin/settings');

        $text = $this->readable($crawler->filter('#part-security .settings-doc__text'));
        self::assertStringContainsString('How to report one is at /security. They were last checked on ', $text);
    }

    public function testSettingsAreChangedAGroupAtATime(): void
    {
        $this->signIn('admin');
        $crawler = $this->client->request('GET', '/admin/settings/site');

        self::assertSelectorTextSame('h1', 'Settings as forms');
        self::assertSame('/admin/settings', $crawler->selectLink('Back to Overview')->attr('href'));
        self::assertSame(['Site', 'Content', 'Addresses', 'Accounts', 'Storage'], $crawler->filter('.q-views a')->each(static fn (Crawler $a): string => $a->text()));
        self::assertSame('page', $crawler->filter('.q-views a')->first()->attr('aria-current'));
        self::assertSame('The language of the site and of new content, as a language tag such as "en", "de" or "pt-BR".', $crawler->filter('#setting-site-locale-help')->text());
        self::assertSame('setting-site-locale-help', $crawler->filter('#setting-site-locale')->attr('aria-describedby'));
        self::assertCount(0, $crawler->filter('[name="settings[theme.active]"], [name="settings[quire.permissions.grants]"]'), 'Those have pages of their own.');

        $home = $this->content('page', 'Home')->published()->create();
        $crawler = $this->client->request('GET', '/admin/settings/site');
        $this->client->submit($crawler->selectButton('Save settings')->form(['settings[site.title]' => 'My site', 'settings[site.homepage]' => 'page', 'settings[site.homepage_page]' => $home->id]));
        self::assertResponseRedirects('/admin/settings/site', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--success', '3 settings saved.');
        self::assertSame('My site', $this->settings()->get('site.title'));
        self::assertSame($home->id, $this->settings()->get('site.homepage_page'));

        // Emptied, a setting that can be empty saves as null.
        $this->client->submit($crawler->selectButton('Save settings')->form(['settings[site.homepage_page]' => '']));
        self::assertNull($this->settings()->get('site.homepage_page'));

        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->selectButton('Back to the default (Site title)')->form());
        self::assertSame('Quire', $this->settings()->get('site.title'));
        self::assertSame('database', $this->settings()->source('site.homepage'), 'Only that one.');
    }

    public function testConfirmingEmailsSaysWhenTheSiteSendsNone(): void
    {
        $this->signIn('admin');
        self::assertSame('Email isn\'t set up on this site, so people can\'t confirm their address yet.', $this->client->request('GET', '/admin/settings/users')->filter('#setting-quire-auth-email_verification-warning')->text(), 'Tests send with null://.');
    }

    public function testConfirmingEmailsSaysNothingWhenTheSiteSendsThem(): void
    {
        $this->signIn('admin');
        $this->client->disableReboot();
        self::getContainer()->set(MailSetup::class, new MailSetup($this->service(UserMailer::class), new Transports(['smtp://smtp.example.com:587'])));
        self::assertCount(0, $this->client->request('GET', '/admin/settings/users')->filter('#setting-quire-auth-email_verification-warning'));
    }

    public function testInvalidValuesAreShownWithTheProblem(): void
    {
        $this->signIn('admin');
        $crawler = $this->client->request('GET', '/admin/settings/content');

        $crawler = $this->client->submit($crawler->selectButton('Save settings')->form(['settings[quire.content.per_page]' => 'ten', 'settings[quire.content.revisions_keep]' => '80']));

        self::assertResponseStatusCodeSame(422);
        self::assertSame('#setting-quire-content-per_page', $crawler->filter('.q-error-summary a')->attr('href'));
        self::assertSame('ten', $crawler->filter('#setting-quire-content-per_page')->attr('value'), 'What was entered, to correct.');
        self::assertSame('true', $crawler->filter('#setting-quire-content-per_page')->attr('aria-invalid'));
        self::assertSame(80, $this->settings()->get('quire.content.revisions_keep'), 'Valid ones are saved.');
        self::assertSame(10, $this->settings()->get('quire.content.per_page'));
    }

    public function testCheckLevelsAreChosenPerCheck(): void
    {
        $this->signIn('admin');
        $crawler = $this->client->request('GET', '/admin/settings/content');

        self::assertSame('Default (Warning)', $crawler->filter('select[name="settings[quire.content.check_levels][core.alt-text]"] option:selected')->text());
        $this->client->submit($crawler->selectButton('Save settings')->form([
            'settings[quire.content.check_levels][core.alt-text]' => 'error',
            'settings[quire.content.check_levels][core.excerpt]' => 'off',
        ]));

        self::assertEqualsCanonicalizing(['core.alt-text' => 'error', 'core.excerpt' => 'off'], $this->settings()->get(ContentChecker::LEVELS_SETTING));

        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->selectButton('Save settings')->form());
        $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--success', 'Nothing changed.');
    }

    public function testThemesCantChangeWhenPinned(): void
    {
        $this->signIn('admin');
        $crawler = $this->client->request('GET', '/admin/themes');

        self::assertResponseIsSuccessful();
        self::assertSame('Whoever runs the site decides which theme is used, so it can’t be changed here.', $crawler->filter('.q-notice--warning')->text());
        self::assertSame('Quire\'s built-in templates in use', $crawler->filter('.look__title')->last()->text());
        self::assertCount(0, $crawler->filter('form[action="/admin/themes"]'));

        // The settings' form has the token the site's pages share.
        $token = (string) $this->client->request('GET', '/admin/settings')->filter('main input[name=_token]')->attr('value');
        $this->client->request('POST', '/admin/themes', ['_token' => $token, 'theme' => 'quire-theme-default']);
        $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--error', 'Whoever runs the site decides which theme is used, so it can’t be changed here.');
    }

    public function testExtensionsAreEnabledAndDisabledAfterConfirming(): void
    {
        [$state, $rebuilds] = $this->unpinExtensions(['quire-admin', 'quire-media']);
        $this->showDeveloperDetails($this->signIn('admin'));

        $crawler = $this->client->request('GET', '/admin/extensions');
        self::assertStringNotContainsString('Delete its data', $crawler->filter('main')->text(), 'Only after choosing to switch it off.');

        $crawler = $this->client->request('GET', '/admin/extensions/quire-media/disable');
        self::assertSelectorTextSame('h1', 'Switch off “Media”?');
        self::assertStringContainsString('Its data and settings are kept', $crawler->filter('main')->text());
        self::assertSame('/admin/extensions/quire-media/purge', $crawler->selectLink('Delete its data as well…')->attr('href'));

        $this->client->submit($crawler->selectButton('Switch off')->form());
        $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--success', 'Switched off: Media.');
        self::assertSame(['quire-admin'], $state->enabledIds());
        self::assertSame([false], $rebuilds->calls);

        $crawler = $this->client->request('GET', '/admin/extensions/quire-media/enable');
        $this->client->submit($crawler->selectButton('Switch on')->form());
        $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--success', 'Switched on: Media.');
        self::assertSame(['quire-admin', 'quire-media'], $state->enabledIds());
        self::assertSame([false, true], $rebuilds->calls, 'With migrations.');
    }

    public function testWhatTheSiteRequiresCantBeDisabledHere(): void
    {
        [$state] = $this->unpinExtensions(['quire-admin'], requiredBySite: ['quire-admin']);
        $admin = $this->signIn('admin');

        $crawler = $this->client->request('GET', '/admin/extensions');
        $row = $crawler->filter('[data-extension="quire-admin"]');
        self::assertCount(1, $row);
        self::assertStringContainsString('Needed by the site', $row->text());
        self::assertCount(0, $row->filter('a'), 'It can\'t be switched off.');

        // Asked for anyway, it's refused and nothing changes.
        $crawler = $this->client->request('GET', '/admin/extensions/quire-admin/disable');
        self::assertSame('Admin is needed by the site, so it can’t be switched off here.', $crawler->filter('.q-notice--error')->text());
        self::assertSame('/admin/extensions', $crawler->filter('main a:contains("Back to extensions")')->attr('href'));
        self::assertSame(['quire-admin'], $state->enabledIds());

        $this->showDeveloperDetails($admin);
        self::assertStringContainsString('The site requires "quire-admin"', $this->client->request('GET', '/admin/extensions/quire-admin/disable')->filter('.q-notice--error .q-technical')->text());
    }

    public function testAdminCantBeSwitchedOffHere(): void
    {
        [$state, , $purges] = $this->unpinExtensions(['quire-admin', 'quire-media', 'quire-forms']);
        $this->signIn('admin');
        $crawler = $this->client->request('GET', '/admin/extensions');
        $row = $crawler->filter('[data-extension="quire-admin"]');
        self::assertStringContainsString('This admin', $row->text(), 'What it does, in its own words.');
        self::assertCount(0, $row->filter('a.q-btn'), 'Not from the page it would take away.');

        // Asked for anyway: not "switch off Media and Forms first", which wouldn't help
        foreach (['disable', 'purge'] as $action) {
            $crawler = $this->client->request('GET', '/admin/extensions/quire-admin/'.$action);
            self::assertSame('Admin is needed by the site, so it can’t be switched off here.', $crawler->filter('.q-notice--error')->text());
            self::assertCount(0, $crawler->filter('main form'));
        }

        $token = (string) $this->client->request('GET', '/admin/settings')->filter('main input[name=_token]')->attr('value');

        foreach (['disable', 'purge'] as $action) {
            $this->client->request('POST', '/admin/extensions/quire-admin/'.$action, ['_token' => $token, 'confirm' => 'Admin']);
            $this->client->followRedirect();
            self::assertSelectorTextSame('.q-notice--error', 'Admin is needed by the site, so it can’t be switched off here.');
        }

        self::assertSame(['quire-admin', 'quire-media', 'quire-forms'], $state->enabledIds());
        self::assertSame([], $purges->purged);
    }

    public function testWithDeveloperDetailsItSaysHowTheCommandLineSwitchesAdminOff(): void
    {
        $this->unpinExtensions(['quire-admin', 'quire-media', 'quire-forms']);
        $this->showDeveloperDetails($this->signIn('admin'));
        $detail = fn (string $action): string => $this->client->request('GET', '/admin/extensions/quire-admin/'.$action)->filter('.q-notice--error .q-technical')->text();

        // With what needs it, or the command would refuse
        $plan = $this->service(ExtensionManager::class)->planDisable(['quire-admin', 'quire-media', 'quire-forms']);
        self::assertSame(1, preg_match('/^The admin doesn\'t switch itself off\. The command line can: "bin\/console quire:extension:disable ([a-z]+(?:[ -][a-z]+)*)"\.$/', $detail('disable'), $found));
        self::assertEqualsCanonicalizing($plan, explode(' ', $found[1]));
        self::assertSame($found[0], $detail('purge'), 'Without --purge: it would delete the data of what needs Admin too.');
    }

    public function testItSaysWhenTheSiteRequiresWhatNeedsAdmin(): void
    {
        $this->unpinExtensions(['quire-admin', 'quire-media'], requiredBySite: ['quire-media']);
        $this->showDeveloperDetails($this->signIn('admin'));

        self::assertStringEndsWith('The site requires "quire-media" ("extra.quire.requires" in its composer.json): remove it from that list first.', $this->client->request('GET', '/admin/extensions/quire-admin/disable')->filter('.q-notice--error .q-technical')->text());
    }

    public function testPurgingTakesTheNameTyped(): void
    {
        [$state, , $purges] = $this->unpinExtensions(['quire-seo']);
        $this->signIn('admin');
        $crawler = $this->client->request('GET', '/admin/extensions/quire-seo/purge');

        $crawler = $this->client->submit($crawler->selectButton('Switch off and delete the data')->form(['confirm' => 'Forms']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextSame('#confirm-error', 'Type the extension’s name to confirm that its data is deleted.');
        self::assertSame([], $purges->purged);

        $this->client->submit($crawler->selectButton('Switch off and delete the data')->form(['confirm' => 'search engines and sharing ']));
        $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--success', 'Switched off, and their data deleted: Search engines and sharing.');
        self::assertSame(['quire-seo'], $purges->purged);
        self::assertSame([], $state->enabledIds());
    }

    public function testAFailedRebuildAfterDeletingTheDataSaysThatItsDeleted(): void
    {
        [$state, , $purges] = $this->unpinExtensions(['quire-seo'], failing: true);
        $this->signIn('admin');
        $crawler = $this->client->request('GET', '/admin/extensions/quire-seo/purge');
        $this->client->submit($crawler->selectButton('Switch off and delete the data')->form(['confirm' => 'Search engines and sharing']));
        $this->client->followRedirect();

        self::assertSelectorTextSame('.q-notice--error', 'Search engines and sharing is marked as off, but the site couldn’t be rebuilt. Whoever runs the site needs to finish it. The data is already deleted.');
        self::assertSame(['quire-seo'], $purges->purged);
        self::assertSame([], $state->enabledIds());
    }

    public function testExtensionsCantChangeWhenPinned(): void
    {
        $this->signIn('admin');
        $crawler = $this->client->request('GET', '/admin/extensions');

        self::assertSame('Whoever runs the site decides which extensions are on, so it can’t be changed here.', $crawler->filter('.q-notice--warning')->text());
        self::assertCount(0, $crawler->filter('.extensions-table .q-btn'));

        $this->client->request('GET', '/admin/extensions/quire-admin/disable');
        self::assertCount(0, $this->client->getCrawler()->filter('form button[type=submit]:contains("Switch off")'));
    }

    /**
     * Extensions as on a site where they aren't pinned, with rebuilds and purges recorded instead of done.
     *
     * @param list<string> $enabled
     * @param list<string> $requiredBySite
     *
     * @return array{ExtensionStateStoreInterface, object{calls: list<bool>}, object{purged: list<string>}}
     */
    private function unpinExtensions(array $enabled, array $requiredBySite = [], bool $failing = false): array
    {
        $state = new class($enabled) implements ExtensionStateStoreInterface {
            /** @param list<string> $ids */
            public function __construct(private array $ids)
            {
            }

            public function enabledIds(): array
            {
                return $this->ids;
            }

            public function readOnlyReason(): ?string
            {
                return null;
            }

            public function enable(array $ids): void
            {
                $this->ids = array_values(array_unique([...$this->ids, ...$ids]));
            }

            public function disable(array $ids): void
            {
                $this->ids = array_values(array_diff($this->ids, $ids));
            }
        };
        $rebuilds = new class($failing) implements AppRebuilderInterface {
            /** @var list<bool> */
            public array $calls = [];

            public function __construct(private readonly bool $failing)
            {
            }

            public function rebuild(bool $migrate, \Closure $output): void
            {
                $this->calls[] = $migrate;

                if ($this->failing) {
                    throw new RebuildFailedException('"bin/console cache:clear" failed with exit code 1.');
                }
            }
        };
        $purges = new class implements ExtensionPurgerInterface {
            /** @var list<string> */
            public array $purged = [];

            public function purge(array $extensions, \Closure $output): void
            {
                array_push($this->purged, ...array_map(static fn (ExtensionManifest $m): string => $m->id, $extensions));
            }
        };

        $container = self::getContainer();
        $manager = new ExtensionManager($this->service(InstalledExtensions::class), $state, $this->service(EventDispatcherInterface::class), requiredBySite: $requiredBySite);
        $container->set(ExtensionManager::class, $manager);
        $container->set(ExtensionSwitcher::class, new ExtensionSwitcher($manager, $purges, $rebuilds));

        return [$state, $rebuilds, $purges];
    }

    /**
     * The text as it's seen: without what's only for screen readers.
     */
    private function readable(Crawler $node): string
    {
        $element = $node->getNode(0)?->cloneNode(true);
        \assert($element instanceof \DOMElement);

        $hidden = new \DOMXPath($element->ownerDocument ?? new \DOMDocument())->query('.//*[contains(concat(" ", @class, " "), " q-sr ")]', $element);

        foreach (false === $hidden ? [] : iterator_to_array($hidden) as $node) {
            if ($node instanceof \DOMNode) {
                $node->parentNode?->removeChild($node);
            }
        }

        return trim((string) preg_replace('/\s+/', ' ', $element->textContent));
    }
}
