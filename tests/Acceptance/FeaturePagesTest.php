<?php

declare(strict_types=1);

namespace App\Tests\Acceptance;

use Quire\Analytics\AnalyticsSettings;
use Quire\Content\Command\CreateContent;
use Quire\Content\ContentWriter;
use Quire\Content\Status;
use Quire\Seo\SeoSettings;
use Quire\Testing\AdminTestCase;
use Quire\Testing\TestInstallation;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The pages of small features: what each does right now, a preview where there's one, and its settings.
 */
final class FeaturePagesTest extends AdminTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-privacy', 'quire-analytics', 'quire-media', 'quire-seo'];

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testSearchEnginesSaysWhatTheyFind(): void
    {
        $this->signIn('admin');
        $writer = $this->service(ContentWriter::class);

        foreach ([['First', null], ['Second', null], ['Third', 'Said in a sentence.']] as [$title, $excerpt]) {
            $post = $writer->create(new CreateContent('post', $title, excerpt: $excerpt));
            $writer->transition($post->id, $post->version, Status::PUBLISH);
        }

        $writer->create(new CreateContent('post', 'A draft, which no search engine finds'));
        $page = $this->open('/admin/search-engines');
        $now = $this->now($page);

        self::assertSame('Needs attention: Posts: 2 without an excerpt, so search results show the start of their text.', $now[0]);
        self::assertContains('Fine: Search engines may list the site.', $now);
        self::assertMatchesRegularExpression('/Fine: The sitemap has [3-9] pages\./', implode(' ', $now));
        self::assertSame('http://localhost/sitemap.xml', $page->selectLink('Open the sitemap')->attr('href'));

        // The list it leads to has the same two
        $list = $this->client->click($page->selectLink('Show them')->link());
        self::assertSame(['First', 'Second'], $this->sorted($list->filter('.content-list tbody th a')->each(static fn (Crawler $a): string => $a->text())));
    }

    public function testRulesThatKeepSearchEnginesAwayAreFirst(): void
    {
        $this->settings()->set(SeoSettings::ROBOTS_RULES, "User-agent: *\nDisallow: /");
        $this->signIn('admin');

        self::assertSame('Needs attention: Search engines are told to stay away.', $this->now($this->open('/admin/search-engines'))[0]);
        self::assertSame('/admin/search-engines#value-quire-seo-robots_rules', $this->open('/admin/settings')->filter('.site-now__item:contains("stay away") a')->attr('href'), 'From the overview, to the setting.');
    }

    public function testTheSearchResultIsTheHomepagesOwn(): void
    {
        $this->signIn('admin');
        $this->settings()->set('site.title', 'Tournament News');
        self::assertStringContainsString('The site has no description', $this->open('/admin/search-engines')->filter('.feature-page__preview')->text());

        $this->settings()->set('site.description', 'Draws and results');
        $result = $this->open('/admin/search-engines')->filter('.placement__search')->text();
        self::assertSame('localhost Tournament News Draws and results', $result);

        $writer = $this->service(ContentWriter::class);
        $home = $writer->create(new CreateContent('page', 'Welcome', body: 'The spring cup, day by day.'));
        $this->settings()->set('site.homepage_page', $home->id);
        $this->settings()->set('site.homepage', 'page');
        self::assertStringNotContainsString('Welcome', $this->open('/admin/search-engines')->filter('.placement__search')->text(), 'Not published, so not what they see.');

        $writer->transition($home->id, $home->version, Status::PUBLISH);
        self::assertSame('localhost Welcome | Tournament News The spring cup, day by day.', $this->open('/admin/search-engines')->filter('.placement__search')->text());
    }

    public function testAnalyticsSaysWhetherVisitsAreCounted(): void
    {
        $this->signIn('admin');
        self::assertSame(['Fine: Visits aren\'t counted: Google Analytics is off.'], $this->now($this->open('/admin/site/quire-analytics')));

        $this->settings()->set(AnalyticsSettings::GA4_ID, 'G-ABC123DEF4');
        self::assertSame(['Needs attention: Nothing is counted here: this isn\'t the site\'s own address, or it\'s a test site.'], $this->now($this->open('/admin/site/quire-analytics')), 'Tests run outside production.');

        $this->settings()->set('quire-privacy.send_in_test', true);
        self::assertSame(['Fine: Google Analytics counts visitors who allow it.'], $this->now($this->open('/admin/site/quire-analytics')));
    }

    public function testMediaSaysWhatTheLibraryHolds(): void
    {
        $this->signIn('admin');
        $page = $this->open('/admin/site/quire-media');

        self::assertSame(['Fine: The library has no files.'], $this->now($page));
        self::assertSame('/admin/media', $page->selectLink('Open the library')->attr('href'));
        self::assertSame('Settings as a form (Media)', $page->filter('.settings-card h2')->text());
    }

    public function testNoneOfItIsOnTheOverviewOrForWhoMayNotSeeIt(): void
    {
        $this->signIn('admin');
        $overview = implode(' ', $this->now($this->open('/admin/settings')));
        self::assertStringContainsString('Search engines may list the site.', $overview);

        foreach (['sitemap', 'library', 'Visits'] as $own) {
            self::assertStringNotContainsString($own, $overview);
        }

        $this->signIn('editor');
        $this->client->request('GET', '/admin/search-engines');
        self::assertResponseStatusCodeSame(403);
    }

    private function open(string $url): Crawler
    {
        $page = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $page;
    }

    /**
     * @return list<string>
     */
    private function now(Crawler $page): array
    {
        return $page->filter('.site-now__text')->each(static fn (Crawler $line): string => $line->text());
    }

    /**
     * @param list<string> $texts
     *
     * @return list<string>
     */
    private function sorted(array $texts): array
    {
        sort($texts);

        return $texts;
    }
}
