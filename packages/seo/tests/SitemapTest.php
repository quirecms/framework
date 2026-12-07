<?php

declare(strict_types=1);

namespace Quire\Seo\Tests;

use Psr\Clock\ClockInterface;
use Quire\Content\Command\UpdateContent;
use Quire\Content\ContentWriter;
use Quire\Fixtures\Pages\PageUrls;
use Quire\Http\SiteAddress;
use Quire\Permission\Permissions;
use Quire\Seo\Internal\Http\SitemapController;
use Quire\Seo\Internal\Sitemap;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Quire\User\Role;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\RouterInterface;

/**
 * /sitemap.xml lists what a visitor who isn't signed in may open, whoever asks first, at the site's
 * configured address (http://localhost in tests), whatever host the crawler used.
 */
final class SitemapTest extends ExtensionTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-seo', 'quire-fixture-pages'];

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
        PageUrls::$more = 0;
        PageUrls::$asked = 0;
        $this->service(Sitemap::class)->forget();
    }

    public function testItListsWhatVisitorsMaySee(): void
    {
        // The homepage is a page, and the list has its own address
        $this->homepagePage();
        $now = $this->service(ClockInterface::class)->now();
        $this->content('post', 'Published')->published()->create();
        $this->content('post', 'Draft')->create();
        $this->content('post', 'Not yet')->scheduled($now->modify('+1 day'))->create();
        $this->content('post', 'Archived')->published()->archived()->create();
        $this->content('post', 'Trashed')->published()->trashed()->create();
        $this->content('page', 'About')->published()->create();
        $this->content('notice', 'For everyone')->fields(['audience' => 'all'])->published()->create();
        $this->content('notice', 'For members')->fields(['audience' => 'members'])->published()->create();

        $urls = $this->allUrls();

        self::assertContains('http://localhost/', $urls);
        self::assertContains('http://localhost/blog', $urls, 'The list has an item.');
        self::assertContains('http://localhost/blog/published', $urls);
        self::assertContains('http://localhost/about', $urls);
        self::assertContains('http://localhost/notices/for-everyone', $urls);
        self::assertContains('http://localhost/fixture/about', $urls);
        foreach (['draft', 'not-yet', 'archived', 'trashed'] as $slug) {
            self::assertNotContains('http://localhost/blog/'.$slug, $urls);
        }
        self::assertNotContains('http://localhost/notices/for-members', $urls, 'Hidden from visitors by a rule.');
    }

    /**
     * The leak this guards against: an editor's request makes the sitemap, which is then kept and served
     * to everyone. It's made as a visitor, so it holds the same bytes whoever asks first.
     */
    public function testAnEditorAskingFirstDoesNotLeakWhatOnlyMembersSee(): void
    {
        $this->content('notice', 'For members')->fields(['audience' => 'members'])->published()->create();
        $this->content('notice', 'For everyone')->fields(['audience' => 'all'])->published()->create();
        $this->permissions()->revoke(Role::GUEST, ['content.page.view']);
        $this->content('page', 'Members area')->published()->create();

        $this->signIn('admin');
        $asAdmin = [$this->fetch('/sitemap.xml'), $this->fetch('/sitemap-content-notice-1.xml')];
        self::assertFalse($this->client->getResponse()->headers->has('Set-Cookie'), 'The same response for everyone: no session cookie.');
        $this->signOut();
        $asGuest = [$this->fetch('/sitemap.xml'), $this->fetch('/sitemap-content-notice-1.xml')];

        self::assertSame($asGuest, $asAdmin);
        self::assertStringNotContainsString('for-members', $asAdmin[1]);
        self::assertStringContainsString('for-everyone', $asAdmin[1]);
        self::assertStringNotContainsString('sitemap-content-page-1.xml', $asAdmin[0], 'A type visitors may not view.');
        $this->client->request('GET', '/sitemap-content-page-1.xml');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheHomepageItemIsListedOnceAsTheHomepage(): void
    {
        $this->homepagePage();

        $urls = $this->allUrls();

        self::assertContains('http://localhost/', $urls);
        self::assertNotContains('http://localhost/welcome', $urls);
    }

    public function testAnEmptyListIsLeftOut(): void
    {
        $this->homepagePage();
        self::assertNotContains('http://localhost/blog', $this->allUrls());

        $this->content('post', 'Hello')->published()->create();
        self::assertContains('http://localhost/blog', $this->allUrls());
    }

    public function testAListShownOnTheHomepageIsListedAsTheHomepage(): void
    {
        $this->setSetting('site.homepage', 'listing');
        $this->content('post', 'Hello')->published()->create();

        $urls = $this->allUrls();

        self::assertContains('http://localhost/', $urls);
        self::assertNotContains('http://localhost/blog', $urls);
    }

    public function testExtensionPagesWithoutPathsThatArentValidOrAProviderThatFails(): void
    {
        $file = $this->fetch('/sitemap-fixture-pages-1.xml');

        self::assertSame(['http://localhost/fixture/about', 'http://localhost/fixture/a&b'], $this->locs($file));
        self::assertStringContainsString('<loc>http://localhost/fixture/a&amp;b</loc>', $file, 'Escaped in the XML.');
        self::assertStringContainsString('<lastmod>2026-01-02T03:04:05Z</lastmod>', $file);
        self::assertStringNotContainsString('evil.test', $file);
        self::assertStringNotContainsString('sitemap-fixture-broken', $this->fetch('/sitemap.xml'), 'Its pages are left out, the rest is served.');
    }

    public function testAProviderWithMoreThan50000PagesGetsTwoFilesFromOnePass(): void
    {
        PageUrls::$more = 50000;

        self::assertStringContainsString('<loc>http://localhost/sitemap-fixture-pages-2.xml</loc>', $this->fetch('/sitemap.xml'));
        self::assertCount(50000, $this->locs($this->fetch('/sitemap-fixture-pages-1.xml')));
        // Its own two valid pages first, then the 50,000 more
        self::assertSame(['http://localhost/fixture/49999', 'http://localhost/fixture/50000'], $this->locs($this->fetch('/sitemap-fixture-pages-2.xml')));
        $this->client->request('GET', '/sitemap-fixture-pages-3.xml');
        self::assertResponseStatusCodeSame(404);
        self::assertSame(1, PageUrls::$asked, 'Asked once, for every file.');
    }

    public function testAnItemsDateChangesOnlyWhenWhatReadersSeeChanges(): void
    {
        $item = $this->content('post', 'Hello')->published()->create();
        $this->connection()->executeStatement("UPDATE quire.content SET published_at = '2026-03-01 10:00:00+00', updated_at = '2026-03-02 10:00:00+00' WHERE id = ?", [$item->id]);
        self::assertStringContainsString('<lastmod>2026-03-02T10:00:00Z</lastmod>', $this->fetch('/sitemap-content-post-1.xml'));

        $writer = $this->service(ContentWriter::class);
        $saved = $writer->update(new UpdateContent($item->id, $item->version)->title('Hello'));
        $this->service(Sitemap::class)->forget();
        self::assertStringContainsString('<lastmod>2026-03-02T10:00:00Z</lastmod>', $this->fetch('/sitemap-content-post-1.xml'), 'A save that changes nothing.');

        $writer->update(new UpdateContent($item->id, $saved->version)->title('Hello, world'));
        self::assertStringNotContainsString('2026-03-02', $this->fetch('/sitemap-content-post-1.xml'), 'Changed, and the sitemap made again at once.');
    }

    public function testItIsMadeAgainWhenContentOrPermissionsChange(): void
    {
        $item = $this->content('post', 'Hello')->published()->create();
        self::assertStringContainsString('/blog/hello', $this->fetch('/sitemap-content-post-1.xml'));

        $this->permissions()->revoke(Role::GUEST, ['content.post.view']);
        self::assertStringNotContainsString('content-post', $this->fetch('/sitemap.xml'));

        $this->permissions()->grant(Role::GUEST, ['content.post.view']);
        $this->service(ContentWriter::class)->transition($item->id, $item->version, 'unpublish');
        self::assertStringNotContainsString('content-post', $this->fetch('/sitemap.xml'));
    }

    public function testAForgedHostStillGetsTheSitesAddress(): void
    {
        $this->content('post', 'Hello')->published()->create();

        $this->client->request('GET', '/sitemap-content-post-1.xml', server: ['HTTP_HOST' => 'evil.test']);
        $file = (string) $this->client->getResponse()->getContent();
        $this->client->request('GET', '/sitemap.xml', server: ['HTTP_HOST' => 'evil.test']);
        $index = (string) $this->client->getResponse()->getContent();

        self::assertSame(['http://localhost/blog/hello'], $this->locs($file));
        self::assertStringNotContainsString('evil.test', $index);
    }

    public function testHttp(): void
    {
        $this->client->request('GET', '/sitemap.xml');
        $response = $this->client->getResponse();

        self::assertSame('application/xml; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
        $etag = (string) $response->getEtag();
        self::assertNotSame('', $etag);

        $this->client->request('GET', '/sitemap.xml', server: ['HTTP_IF_NONE_MATCH' => $etag]);
        self::assertResponseStatusCodeSame(304);

        $this->client->request('HEAD', '/sitemap.xml');
        self::assertResponseIsSuccessful();

        foreach (['/sitemap-nope-1.xml', '/sitemap-home-0.xml', '/sitemap-home-2.xml', '/sitemap-Home-1.xml'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(404, $path);
        }
    }

    /**
     * Every file is valid XML in the sitemaps.org namespace, with a <loc> per entry and dates in UTC.
     */
    public function testWellFormed(): void
    {
        PageUrls::$more = 2;
        $this->content('post', 'Fish & chips')->published()->create();

        foreach ([$this->fetch('/sitemap.xml'), ...array_map($this->fetch(...), $this->files())] as $xml) {
            $document = new \DOMDocument();
            self::assertTrue($document->loadXML($xml), $xml);
            self::assertSame('http://www.sitemaps.org/schemas/sitemap/0.9', $document->documentElement?->namespaceURI);
            foreach ($document->getElementsByTagName('lastmod') as $date) {
                self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $date->textContent);
            }
        }
    }

    public function testWithoutTheSitesAddressThereIsNoSitemap(): void
    {
        $address = new SiteAddress($this->service(RouterInterface::class), $this->service(RequestStack::class), '');
        $controller = new SitemapController($this->service(Sitemap::class), $address);

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessageIsOrContains('The sitemap needs the site\'s address (DEFAULT_URI).');

        $controller->index(Request::create('http://localhost/sitemap.xml'));
    }

    private function homepagePage(): void
    {
        $this->content('page', 'Welcome')->published()->create();
        $this->setSetting('site.homepage', 'page');
        $this->setSetting('site.homepage_page', '/welcome');
    }

    private function permissions(): Permissions
    {
        return $this->service(Permissions::class);
    }

    private function fetch(string $path): string
    {
        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful($path);

        return (string) $this->client->getResponse()->getContent();
    }

    /**
     * @return list<string> The index's files, as paths
     */
    private function files(): array
    {
        return array_map(static fn (string $url): string => (string) parse_url($url, \PHP_URL_PATH), $this->locs($this->fetch('/sitemap.xml')));
    }

    /**
     * @return list<string> Every URL of every file
     */
    private function allUrls(): array
    {
        return array_merge(...array_map(fn (string $path): array => $this->locs($this->fetch($path)), $this->files()));
    }

    /**
     * @return list<string>
     */
    private function locs(string $xml): array
    {
        $document = new \DOMDocument();
        $document->loadXML($xml);

        return array_map(static fn (\DOMNode $loc): string => $loc->textContent, iterator_to_array($document->getElementsByTagName('loc'), false));
    }
}
