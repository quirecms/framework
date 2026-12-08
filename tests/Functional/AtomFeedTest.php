<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Quire\Content\Internal\AtomFeed;
use Quire\Http\SiteAddress;
use Quire\Permission\Internal\ContentAbilities;
use Quire\Permission\Permissions;
use Quire\Testing\ExtensionTestCase;
use Quire\User\Role;

/**
 * A listing's Atom feed, at its address plus /feed.atom.
 */
final class AtomFeedTest extends ExtensionTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-privacy'];

    #[\Override]
    protected static ?string $theme = 'quire-theme-default';

    protected function setUp(): void
    {
        parent::setUp();
        // The homepage shows an edition, so the list keeps its own address, /blog.
        $this->setSetting('site.homepage', 'edition');
    }

    public function testTheNewestPublishedItemsOfTheListing(): void
    {
        $this->content('post', 'Older')->body('First *post*.')->published(new \DateTimeImmutable('2026-12-01 10:00:00+00:00'))->create();
        $newer = $this->content('post', 'Newer & better')->excerpt('What is new.')->published(new \DateTimeImmutable('2026-12-05 10:00:00+00:00'))->create();
        $this->content('post', 'A draft')->create();
        $this->content('post', 'Scheduled')->scheduled(new \DateTimeImmutable('+1 day'))->create();
        $this->content('page', 'A page')->published()->create();

        $feed = $this->feed('/blog/feed.atom');

        self::assertResponseHeaderSame('Content-Type', AtomFeed::CONTENT_TYPE);
        self::assertSame(['Newer & better', 'Older'], $this->texts($feed, '//a:entry/a:title'), 'Newest first; no drafts, scheduled items or other types.');
        $site = self::getContainer()->get(SiteAddress::class)->configured();
        self::assertSame($site.'/blog/feed.atom', $this->texts($feed, '/a:feed/a:link[@rel="self"]/@href')[0]);
        self::assertSame($site.'/blog/newer-and-better', $this->texts($feed, '//a:entry[1]/a:link[@rel="alternate"]/@href')[0]);
        self::assertSame(['urn:uuid:'.$newer->id], $this->texts($feed, '//a:entry[1]/a:id'));
        self::assertSame(['2026-12-05T10:00:00Z'], $this->texts($feed, '//a:entry[1]/a:published'));
        self::assertSame(['What is new.'], $this->texts($feed, '//a:entry[1]/a:summary'));
        self::assertSame([], $this->texts($feed, '//a:entry/a:content'), 'Summaries only, by default.');
        self::assertSame(['Quire'], $this->texts($feed, '/a:feed/a:author/a:name'), 'By the site, not by a person.');
    }

    public function testFullTextWithoutShortcodes(): void
    {
        $this->setSetting(AtomFeed::FULL_TEXT_SETTING, true);
        $this->content('post', 'With a list of services')->body("Our *services*:\n\n[[privacy_services]]\n\nThe end.")->published()->create();

        $html = $this->texts($this->feed('/blog/feed.atom'), '//a:entry/a:content[@type="html"]')[0] ?? '';

        self::assertStringContainsString('<em>services</em>', $html);
        self::assertStringContainsString('The end.', $html);
        self::assertStringNotContainsString('quire-privacy-services', $html, 'What a shortcode shows depends on who looks: never in a feed.');
        self::assertStringNotContainsString("\u{E000}", $html, 'Nor its placeholder.');
    }

    public function testWhatEveryoneMayReadIsCachedPubliclyAndWhatAMemberMayNot(): void
    {
        $this->content('post', 'Hello')->published()->create();

        // As a feed reader asks: without a session.
        $this->feed('/blog/feed.atom');
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('public'), (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame(['Cookie'], $this->client->getResponse()->getVary());
        $this->client->request('GET', '/blog/feed.atom', server: ['HTTP_IF_NONE_MATCH' => (string) $this->client->getResponse()->getEtag()]);
        self::assertResponseStatusCodeSame(304, 'Unchanged: a feed reader gets nothing new.');

        $this->signIn($this->createUser('Mia', [Role::MEMBER]));
        $this->feed('/blog/feed.atom');
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('private'), 'Signed in: for this reader only.');
        self::assertFalse($this->client->getResponse()->headers->hasCacheControlDirective('public'));
    }

    public function testNoFeedAndNoLinkWhereEveryoneMayNotReadTheListing(): void
    {
        $this->content('post', 'Hello')->published()->create();
        $crawler = $this->client->request('GET', '/blog');
        self::assertSame('/blog/feed.atom', parse_url((string) $crawler->filter('link[rel=alternate][type="application/atom+xml"]')->attr('href'), \PHP_URL_PATH), 'The listing points to its feed.');

        // Members only: a feed reader, which asks without signing in, can't read it.
        $ability = ContentAbilities::name('post', 'view');
        $permissions = $this->service(Permissions::class);
        $permissions->revoke(Role::GUEST, [$ability]);
        $permissions->grant(Role::MEMBER, [$ability]);

        $this->client->request('GET', '/blog/feed.atom');
        self::assertResponseRedirects('http://localhost/login', 302, 'Asked to sign in, as on the listing.');
        self::assertStringNotContainsString('Hello', (string) $this->client->getResponse()->getContent());

        $this->signIn($this->createUser('Mia', [Role::MEMBER]));
        $crawler = $this->client->request('GET', '/blog');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('link[type="application/atom+xml"]'), 'No link a feed reader couldn\'t follow.');
    }

    public function testOnlyAtTheListingsOwnAddress(): void
    {
        $this->content('post', 'Hello')->published()->create();
        $this->content('page', 'About')->published()->create();

        foreach (['/about/feed.atom', '/blog/hello/feed.atom', '/nothing/feed.atom', '/feed.atom'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $url);
        }

        // The homepage's listing: at the site's root.
        $this->setSetting('site.homepage', 'listing');
        $this->feed('/feed.atom');
    }

    private function feed(string $url): \DOMXPath
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful($url);
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML((string) $this->client->getResponse()->getContent(), \LIBXML_NONET), 'Well-formed XML.');
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('a', 'http://www.w3.org/2005/Atom');

        return $xpath;
    }

    /**
     * @return list<string>
     */
    private function texts(\DOMXPath $xpath, string $query): array
    {
        $texts = [];
        $nodes = $xpath->query($query);
        self::assertNotFalse($nodes, $query);

        foreach ($nodes as $node) {
            $texts[] = $node instanceof \DOMNode ? $node->textContent : (string) $node->nodeValue;
        }

        return $texts;
    }
}
