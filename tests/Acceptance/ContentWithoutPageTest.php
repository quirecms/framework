<?php

declare(strict_types=1);

namespace App\Tests\Acceptance;

use Quire\Content\Check\CheckResult;
use Quire\Content\Check\ContentChecker;
use Quire\Content\Command\UpdateContent;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\ContentWriter;
use Quire\Content\Permalink\Console\RedirectTargets;
use Quire\Content\Permalink\NoPageException;
use Quire\Content\Permalink\Permalinks;
use Quire\Content\Query\LatestPublished;
use Quire\Content\Twig\ContentRuntime;
use Quire\PublicUrl\PublicUrl;
use Quire\PublicUrl\PublicUrls;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Content that isn't a page: a type whose items have none (people named as authors), and an item taken
 * off the site. It has no URL anywhere, the default theme names it without linking it, and what would
 * lead to it says why it doesn't.
 */
final class ContentWithoutPageTest extends ExtensionTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-fixture-pageless', 'quire-seo', 'quire-search'];

    #[\Override]
    protected static ?string $theme = 'quire-theme-default';

    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testItemsOfATypeWithoutPagesAreReadButHaveNoUrl(): void
    {
        $ada = $this->content('contributor', 'Ada Lovelace')->published()->create();
        $this->content('paper', 'On engines')->fields(['by' => [$ada->id]])->published()->create();
        $permalinks = $this->service(Permalinks::class);

        self::assertFalse($permalinks->hasPage($ada));
        self::assertNull($this->service(ContentRuntime::class)->url($ada), 'quire_url() is null for it.');
        $this->assertNoUrl($ada);
        $this->client->request('GET', '/contributor/ada-lovelace');
        self::assertResponseStatusCodeSame(404, 'Its path shows nothing.');

        $paper = $this->service(ContentRepository::class)->query('paper')->with('by')->first();
        self::assertInstanceOf(Content::class, $paper);
        $authors = $paper->attribute('by');
        self::assertIsArray($authors);
        self::assertSame(['Ada Lovelace'], array_map(static fn (mixed $by): string => $by instanceof Content ? $by->title : '?', $authors), 'A paper still names it as its author.');
        $this->client->request('GET', '/papers/on-engines');
        self::assertResponseIsSuccessful();

        $grace = $this->content('contributor', 'Grace Hopper')->hasPage(true)->published()->create();
        self::assertTrue($permalinks->hasPage($grace), 'An item can be given its page anyway.');
        $this->client->request('GET', '/contributor/grace-hopper');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Grace Hopper');
    }

    public function testAnItemTakenOffTheSiteLeavesEveryListAndItsPathsLeadElsewhere(): void
    {
        // The homepage shows papers, so the posts' list and feed are at /blog
        $this->setSetting('site.homepage_listing', 'paper');
        $post = $this->content('post', 'Old news')->published()->create();
        $this->client->request('GET', '/blog/old-news');
        self::assertResponseIsSuccessful();
        $post = $this->update($post, static fn (UpdateContent $change): UpdateContent => $change->slug('older-news'));
        $post = $this->update($post, static fn (UpdateContent $change): UpdateContent => $change->hasPage(false));

        foreach (['/blog/older-news', '/blog/old-news'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(404, $path.': neither its current path nor an earlier one shows it.');
        }

        $this->assertNoUrl($post);
        self::assertNotContains($post->id, array_map(static fn (Content $item): string => $item->id, $this->service(LatestPublished::class)->items()), 'Not among the latest items.');
        $this->client->request('GET', '/blog/feed.atom');
        self::assertStringNotContainsString('Older news', (string) $this->client->getResponse()->getContent(), 'Not in the feed.');
        $this->client->request('GET', '/search', ['q' => 'older news']);
        self::assertSelectorTextNotContains('main', 'Older news', 'Not in search results.');

        // A redirect at its path applies, since nothing is published there
        $this->service(RedirectTargets::class)->add('/blog/older-news', 'https://example.com/news', 301);
        $this->client->request('GET', '/blog/older-news');
        self::assertResponseRedirects('https://example.com/news', 301);

        // Taking a page off the site is kept in the activity log with what it was, like a new slug
        $entries = $this->audited('content.updated', $post->id);
        self::assertCount(2, $entries, 'One entry each: changes of the address aren\'t merged.');
        self::assertSame([['slug' => 'old-news'], ['slug' => 'older-news']], [$entries[0]->details['from'] ?? null, $entries[0]->details['to'] ?? null]);
        self::assertSame([['has_page' => null], ['has_page' => false]], [$entries[1]->details['from'] ?? null, $entries[1]->details['to'] ?? null]);

        $this->update($post, static fn (UpdateContent $change): UpdateContent => $change->hasPage(null));
        $this->client->request('GET', '/blog/older-news');
        self::assertResponseIsSuccessful('Given back, it\'s at its URL again, before any redirect.');
    }

    public function testThoseWhoMayPreviewDraftsDontGetAPageForItEither(): void
    {
        $this->content('post', 'Unseen draft')->hasPage(false)->create();
        $this->signIn('admin');

        $this->client->request('GET', '/blog/unseen-draft');

        self::assertResponseStatusCodeSame(404);
    }

    public function testNeighborsSkipItAndListsNameItWithoutALink(): void
    {
        $this->content('post', 'First')->published(new \DateTimeImmutable('-3 days'))->create();
        $this->content('post', 'Second')->hasPage(false)->published(new \DateTimeImmutable('-2 days'))->create();
        $this->content('post', 'Third')->published(new \DateTimeImmutable('-1 day'))->create();
        $this->content('post', 'Newest')->hasPage(false)->published()->create();

        $first = $this->page('/blog/first');
        self::assertSame('Third', $first->filter('.qd-newer .qd-next__title')->text(), 'The newer neighbor is the next with a page.');
        self::assertCount(1, $first->filter('.qd-newer a[href="/blog/third"]'));
        $third = $this->page('/blog/third');
        self::assertSame('First', $third->filter('.qd-older .qd-next__title')->text());
        self::assertCount(0, $third->filter('.qd-newer a'), 'Nothing newer has a page.');

        // The homepage's edition: the newest leads, named without a link
        $home = $this->page('/');
        self::assertSame('Newest', $home->filter('#lead-heading')->text());
        self::assertCount(0, $home->filter('#lead-heading a, .qd-readmore'), 'No link, and no "Read the story".');
        self::assertContains('Second', $home->filter('.qd-week li')->each(static fn (Crawler $li): string => $li->text()), 'Listed with the others…');
        self::assertNotContains('Second', $home->filter('.qd-week a')->each(static fn (Crawler $a): string => $a->text()), '…without a link.');

        // The posts' own list, once the homepage shows another
        $this->setSetting('site.homepage_listing', 'paper');
        $list = $this->page('/blog');
        self::assertContains('Second', $list->filter('.qd-row h3')->each(static fn (Crawler $h): string => $h->text()));
        self::assertNotContains('Second', $list->filter('.qd-row h3 a')->each(static fn (Crawler $a): string => $a->text()), 'The list names it without a link.');
    }

    public function testThePagesAroundItNameItWithoutALink(): void
    {
        $handbook = $this->content('page', 'Handbook')->hasPage(false)->published()->create();
        $this->content('page', 'Intro')->parent($handbook)->published()->create();
        $guide = $this->content('page', 'Guide')->published()->create();
        $this->content('page', 'Start')->parent($guide)->published()->create();
        $this->content('page', 'Notes')->parent($guide)->hasPage(false)->published()->create();

        $intro = $this->page('/handbook/intro');
        self::assertSame('Handbook › Intro', $intro->filter('.qd-crumbs')->text(), 'Its breadcrumb step is there…');
        self::assertCount(0, $intro->filter('.qd-crumbs a'), '…without a link.');

        $start = $this->page('/guide/start');
        self::assertSame(['Guide'], $start->filter('.qd-crumbs a')->each(static fn (Crawler $a): string => $a->text()));
        self::assertSame(['Notes'], $start->filter('.qd-in-section .qd-unlinked b')->each(static fn (Crawler $b): string => $b->text()), 'Also in the section, unlinked.');

        $section = $this->page('/guide');
        self::assertSame(['Notes'], $section->filter('.qd-section-map .qd-unlinked h3')->each(static fn (Crawler $h): string => $h->text()), 'In the section\'s map, unlinked.');
        self::assertSame(['Start'], $section->filter('.qd-section-map a h3')->each(static fn (Crawler $h): string => $h->text()));
        self::assertNotContains('Handbook', $this->navigation($section), 'Not in the site\'s navigation.');
    }

    public function testWhatWouldLeadToItSaysWhyItDoesnt(): void
    {
        $this->content('contributor', 'Ada Lovelace')->published()->create();
        $post = $this->content('post', 'Credits')->body('Thanks to [Ada](/contributor/ada-lovelace).')->create();

        $findings = array_map(static fn (CheckResult $result): string => $result->finding->message, [...$this->service(ContentChecker::class)->check($post)->errors(), ...$this->service(ContentChecker::class)->check($post)->warnings()]);
        self::assertContains('The link to “/contributor/ada-lovelace” leads to no page: “Ada Lovelace” has no page of its own.', $findings);

        try {
            $this->service(RedirectTargets::class)->add('/people/ada', '/contributor/ada-lovelace', 301);
            self::fail('A redirect to an item without a page leads nowhere.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('"Ada Lovelace" has no page of its own, so a redirect to "/contributor/ada-lovelace" would lead nowhere. Redirect to another page, or give the item its page.', $e->getMessage());
        }
    }

    public function testTheHomepagesItemKeepsItsPage(): void
    {
        $home = $this->content('page', 'Welcome')->hasPage(false)->published()->create();
        $this->setSetting('site.homepage', 'page');
        $this->setSetting('site.homepage_page', $home->id);

        self::assertTrue($this->service(Permalinks::class)->hasPage($home), 'The site chose to show it at "/".');
        self::assertSame('Welcome', $this->page('/')->filter('h1')->text());
    }

    public function testAnItemReadAsItWasStoredBeforeFollowsItsType(): void
    {
        $post = $this->content('post', 'Older row')->published()->create();
        $row = $this->connection()->fetchAssociative('SELECT '.str_replace(', has_page', '', ContentRepository::COLUMNS).' FROM quire.content WHERE id = ?', [$post->id]);
        self::assertIsArray($row);

        $read = ContentRepository::hydrate($row);

        self::assertNull($read->hasPage);
        self::assertTrue($this->service(Permalinks::class)->hasPage($read));
    }

    private function assertNoUrl(Content $item): void
    {
        try {
            $this->service(Permalinks::class)->url($item);
            self::fail('An item without a page has no URL.');
        } catch (NoPageException $e) {
            self::assertStringContainsString('has no page of its own', $e->getMessage());
        }

        $paths = array_map(static fn (PublicUrl $url): string => $url->path, array_merge(...array_values($this->service(PublicUrls::class)->all())));
        self::assertSame([], array_values(array_filter($paths, static fn (string $path): bool => str_contains($path, $item->slug))), 'Not in the sitemap.');
    }

    /**
     * @param \Closure(UpdateContent): UpdateContent $change
     */
    private function update(Content $item, \Closure $change): Content
    {
        return $this->service(ContentWriter::class)->update($change(new UpdateContent($item->id, $item->version)));
    }

    private function page(string $path): Crawler
    {
        $crawler = $this->client->request('GET', $path);
        self::assertResponseIsSuccessful($path.': '.$this->client->getResponse()->getStatusCode().' '.$this->client->getResponse()->headers->get('Location'));
        self::assertCount(0, $crawler->filter('a[href=""]'), $path.': no link leads back to the page it\'s on.');

        return $crawler;
    }

    /**
     * @return list<string>
     */
    private function navigation(Crawler $page): array
    {
        return $page->filter('header nav a')->each(static fn (Crawler $a): string => $a->text());
    }
}
