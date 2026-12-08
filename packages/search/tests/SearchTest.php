<?php

declare(strict_types=1);

namespace Quire\Search\Tests;

use Psr\Cache\CacheItemPoolInterface;
use Quire\Permission\Permissions;
use Quire\Runtime\SiteReport;
use Quire\Search\Internal\Http\SearchController;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The search page: what it finds (only what the visitor may see), how it ranks and filters, and what it
 * refuses.
 */
final class SearchTest extends ExtensionTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-search', 'quire-fixture-search'];

    /** A real theme: its layout's own variables mustn't change the page's */
    #[\Override]
    protected static ?string $theme = 'quire-theme-default';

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
    }

    public function testAnItemTitledWithTheTermRanksAboveOneThatMentionsIt(): void
    {
        $this->post('Notes from the week', 'We also looked at caching, briefly.');
        $this->post('Caching', 'How the site keeps pages.');

        $page = $this->search('caching');

        self::assertSame(['Caching', 'Notes from the week'], $this->titles($page));
        self::assertStringContainsString('<mark>caching</mark>', $page->filter('.quire-search__snippet')->last()->html());
        self::assertSame('2 results for “caching”', $page->filter('h2')->text());
        self::assertSame('“caching”: 2 results · Search · '.$this->siteTitle(), $page->filter('title')->text());
    }

    public function testOnlyWhatTheVisitorMaySeeIsFoundOrCounted(): void
    {
        $this->post('Kiwi public', 'kiwi');
        $this->content('post', 'Kiwi draft')->body('kiwi')->create();
        $this->content('post', 'Kiwi later')->body('kiwi')->scheduled(new \DateTimeImmutable('+1 year'))->create();
        $this->content('post', 'Kiwi trashed')->body('kiwi')->published(new \DateTimeImmutable('2020-01-01'))->trashed()->create();
        $this->content('page', 'Kiwi page')->body('kiwi')->published(new \DateTimeImmutable('2020-01-01'))->create();

        self::assertSame(['Kiwi page', 'Kiwi public'], $this->sorted($this->titles($this->search('kiwi'))));

        // Posts no longer open to visitors: neither found nor counted
        $this->service(Permissions::class)->revoke('guest', ['content.post.view']);
        $page = $this->search('kiwi');
        self::assertSame(['Kiwi page'], $this->titles($page));
        self::assertStringContainsString('News (0)', $page->filter('nav.quire-search__filters')->text());
    }

    public function testAnEditorFindsOnlyWhatIsPublishedToo(): void
    {
        $this->post('Quince public', 'quince');
        $this->content('post', 'Quince draft')->body('quince')->create();
        $this->signIn('editor');

        self::assertSame(['Quince public'], $this->titles($this->search('quince')), 'Search is for the site as published, whoever asks.');
    }

    public function testGroupsFilterWithCountsAndTheirOwnConditions(): void
    {
        $this->post('Lemon in English', 'lemon');
        $this->content('post', 'Zitrone auf Deutsch')->body('lemon')->locale('de')->published(new \DateTimeImmutable('2020-01-01'))->create();
        $this->content('page', 'Lemon page')->body('lemon')->published(new \DateTimeImmutable('2020-01-01'))->create();

        $all = $this->search('lemon');
        self::assertSame(['Lemon in English', 'Lemon page'], $this->sorted($this->titles($all)), 'A group\'s conditions apply in "All" too.');
        self::assertSame(['All (2)', 'News (1)', 'Pages (1)'], $all->filter('nav.quire-search__filters a')->each(static fn (Crawler $link): string => $link->text()));
        self::assertSame('All (2)', $all->filter('nav.quire-search__filters a[aria-current="page"]')->text());

        $news = $this->search('lemon', ['type' => 'news']);
        self::assertSame(['Lemon in English'], $this->titles($news));
        self::assertSame('News (1)', $news->filter('nav.quire-search__filters a[aria-current="page"]')->text());
        self::assertSame('news', $news->filter('input[name="type"]')->attr('value'), 'Searching again stays in the group.');

        self::assertSame(['Lemon page'], $this->titles($this->search('lemon', ['type' => 'pages'])));
        self::assertCount(2, $this->titles($this->search('lemon', ['type' => 'nonsense'])), 'An unknown group is all of them.');
    }

    public function testNothingFoundHidesTheFiltersAndSaysSo(): void
    {
        $page = $this->search('zzzqqq');

        self::assertSame('No results for “zzzqqq”', $page->filter('h2')->text());
        self::assertCount(0, $page->filter('nav.quire-search__filters'));
        self::assertSame('“zzzqqq”: no results · Search · '.$this->siteTitle(), $page->filter('title')->text());
    }

    public function testItIsNeverIndexedOrShared(): void
    {
        $page = $this->search('anything');
        $response = $this->client->getResponse();

        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame(['noindex'], $page->filter('meta[name="robots"]')->each(static fn (Crawler $meta): string => (string) $meta->attr('content')), 'Once, from the head.');

        $this->client->request('GET', '/search');
        self::assertResponseIsSuccessful();
        self::assertSame('', $this->client->getCrawler()->filter('#quire-search-q')->attr('value'));
    }

    public function testWhatAVisitorTypesIsEscapedAndParsedOnlyAsSearchTerms(): void
    {
        $this->post('Quotes "and" operators', 'alpha beta');

        foreach (['<script>alert(1)</script>', '"alpha" -beta or', '\'; DROP TABLE quire.content; --', 'alpha & | ! :*'] as $terms) {
            $page = $this->search($terms);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('<script>alert', (string) $this->client->getResponse()->getContent());
            self::assertCount(1, $page->filter('h1'));
        }

        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.content'));
    }

    public function testTooLongAQueryIsRefusedAndPagesAreBounded(): void
    {
        $this->search(str_repeat('a', SearchController::MAX_LENGTH + 1));
        self::assertResponseStatusCodeSame(400);
        self::assertSelectorTextContains('[role="alert"]', 'Use at most 200 characters.');

        for ($i = 1; $i <= 12; ++$i) {
            $this->post('Melon '.$i, 'melon');
        }

        self::assertCount(2, $this->titles($this->search('melon', ['page' => '2'])));
        self::assertCount(10, $this->titles($this->search('melon', ['page' => '0'])), 'Out of range: the first page.');
        self::assertCount(10, $this->titles($this->search('melon', ['page' => '51'])));
        self::assertCount(10, $this->titles($this->search('melon', ['page' => 'abc'])));
        self::assertSame('11', $this->search('melon', ['page' => '2'])->filter('ol')->attr('start'));
    }

    public function testOneAddressMaySearchThirtyTimesAMinute(): void
    {
        for ($i = 0; $i < SearchController::LIMIT; ++$i) {
            $this->search('fig');
            self::assertResponseIsSuccessful();
        }

        $this->search('fig');
        self::assertResponseStatusCodeSame(429);

        $this->search('fig', server: ['REMOTE_ADDR' => '10.0.0.2']);
        self::assertResponseIsSuccessful();
    }

    public function testTheReportNamesAPageAtTheSearchPagesAddress(): void
    {
        // Made before the extension was enabled: new items can't take the address
        $page = $this->content('page', 'Find things')->slug('find')->published(new \DateTimeImmutable('2020-01-01'))->create();
        $this->connection()->update('quire.content', ['slug' => 'search'], ['id' => $page->id]);

        self::assertContains('“Find things” has the address /search, which is the search page\'s: visitors get the search page. Change the item\'s address.', $this->service(SiteReport::class)->report()['warnings']);
    }

    private function post(string $title, string $body): void
    {
        $this->content('post', $title)->body($body)->published(new \DateTimeImmutable('2020-01-01'))->create();
    }

    /**
     * @param array<string, string> $parameters
     * @param array<string, string> $server
     */
    private function search(string $terms, array $parameters = [], array $server = []): Crawler
    {
        return $this->client->request('GET', '/search', ['q' => $terms, ...$parameters], [], $server);
    }

    /**
     * @return list<string>
     */
    private function titles(Crawler $page): array
    {
        return $page->filter('.quire-search__results h3')->each(static fn (Crawler $title): string => $title->text());
    }

    /**
     * @param list<string> $titles
     *
     * @return list<string>
     */
    private function sorted(array $titles): array
    {
        sort($titles);

        return $titles;
    }

    private function siteTitle(): string
    {
        return $this->client->getCrawler()->filter('title')->count() > 0 ? array_last(explode(' · ', $this->client->getCrawler()->filter('title')->text())) : '';
    }
}
