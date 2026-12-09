<?php

declare(strict_types=1);

namespace App\Tests\Acceptance;

use Quire\Content\Command\UpdateContent;
use Quire\Content\Content;
use Quire\Content\ContentWriter;
use Quire\Content\Exception\InvalidContentException;
use Quire\Content\Permalink\NoPageException;
use Quire\Content\Permalink\Permalinks;
use Quire\Content\Twig\ContentRuntime;
use Quire\PublicUrl\PublicUrl;
use Quire\PublicUrl\PublicUrls;
use Quire\Testing\ContentUrlsContract;
use Quire\Testing\Database\QueryLog;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;

/**
 * A type whose extension gives its items' URLs and serves their pages (manuals by product and path): every
 * part of Quire that links to content links there, and the extension's routes answer for exactly those URLs.
 */
final class ContentUrlsTest extends ExtensionTestCase
{
    use ContentUrlsContract;

    #[\Override]
    protected static array $extensions = ['quire-fixture-pageless', 'quire-seo', 'quire-search'];

    #[\Override]
    protected static ?string $theme = 'quire-theme-default';

    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testItemsAreLinkedWhereTheirExtensionSays(): void
    {
        $install = $this->manual('Installing the gate', 'gate', 'install');

        self::assertTrue($this->service(Permalinks::class)->hasPage($install));
        self::assertSame('/manuals/gate/install', $this->service(Permalinks::class)->path($install));
        self::assertSame('/manuals/gate/install', $this->service(ContentRuntime::class)->url($install), 'quire_url()');
        self::assertContains('/manuals/gate/install', $this->sitemap(), 'The sitemap.');

        $crawler = $this->client->request('GET', '/search', ['q' => 'installing']);
        self::assertResponseIsSuccessful();
        self::assertContains('/manuals/gate/install', $crawler->filter('main a')->each(static fn ($a): string => (string) $a->attr('href')), 'A search result.');
    }

    public function testTheRoutesServeExactlyTheseUrls(): void
    {
        $items = [
            $this->manual('Installing the gate', 'gate', 'install'),
            $this->manual('Upgrading the gate', 'gate', 'guides/upgrade'),
            $this->manual('Installing the id', 'id', 'install'),
        ];

        $this->assertUrlsServeTheirItems($items, static fn (string $path): array => [
            str_replace('/manuals/gate/', '/manuals/nope/', str_replace('/manuals/id/', '/manuals/nope/', $path)),
            $path.'-not',
            preg_replace('#/[^/]+$#', '/missing', $path) ?? $path.'/missing',
        ]);
    }

    public function testAnItemItsExtensionDoesntListKeepsItsPage(): void
    {
        $current = $this->manual('Installing the gate', 'gate', 'install');
        $older = $this->content('manual', 'Installing the old gate')->fields(['product' => 'gate', 'path' => 'old/install', 'older' => true])->published()->create();

        self::assertTrue($this->service(Permalinks::class)->isListed($current));
        self::assertFalse($this->service(Permalinks::class)->isListed($older));
        self::assertContains('/manuals/gate/install', $this->sitemap());
        self::assertNotContains('/manuals/gate/old/install', $this->sitemap(), 'Not in the sitemap...');
        self::assertSame('/manuals/gate/old/install', $this->service(ContentRuntime::class)->url($older), '...still linked...');
        $this->client->request('GET', '/manuals/gate/old/install');
        self::assertResponseIsSuccessful('...and still served.');

        $this->assertUrlsServeTheirItems([$current, $older], static fn (string $path): array => [$path.'-not']);
    }

    public function testTheContractCatchesAListedPageThatSaysNoindex(): void
    {
        $manual = $this->manual('Installing the gate', 'gate', 'install');
        // The page, read from the database, says noindex; the item as given is listed
        $this->connection()->executeStatement("UPDATE quire.content SET fields = fields || '{\"older\": true}' WHERE id = ?", [$manual->id]);

        try {
            $this->assertUrlsServeTheirItems([$manual], static fn (string $path): array => [$path.'-not']);
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            self::assertStringContainsString('/manuals/gate/install is listed, so its page doesn\'t say noindex', $e->getMessage());

            return;
        }
        self::fail('The contract let a listed page say noindex.');
    }

    public function testTheContractCatchesRoutesThatServeAnotherItem(): void
    {
        $gate = $this->manual('Installing the gate', 'gate', 'install');
        $this->manual('Installing the id', 'id', 'install');

        try {
            // A near miss that's really another item's URL: its route serves that item, not a 404
            $this->assertUrlsServeTheirItems([$gate], static fn (string $path): array => [str_replace('/gate/', '/id/', $path)]);
            self::fail('The contract passes only when the near misses answer 404.');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            self::assertStringContainsString('/manuals/id/install, one segment off /manuals/gate/install, answers 404', $e->getMessage());
        }
    }

    public function testFindingUrlsMakesNoQueryPerItem(): void
    {
        $this->manual('One', 'gate', 'one');
        $this->manual('Two', 'gate', 'two');
        $few = $this->sitemapQueries();

        foreach (['three', 'four', 'five', 'six', 'seven'] as $page) {
            $this->manual(ucfirst($page), 'gate', $page);
        }

        self::assertSame($few, $this->sitemapQueries(), 'The sitemap of 7 manuals runs as many queries as that of 2.');
    }

    public function testAUrlNoRouteServesIsRefused(): void
    {
        try {
            $this->content('manual', 'Broken')->fields(['product' => 'Gate', 'path' => 'install'])->published()->create();
            self::fail('A manual whose URL no route serves is refused.');
        } catch (InvalidContentException $e) {
            self::assertStringContainsString('No page of the site serves /manuals/Gate/install, the URL Quire\\Fixtures\\Pageless\\ManualUrls gives this item.', $e->getMessage());
        }
    }

    public function testAPathThatWouldLeadElsewhereIsRefused(): void
    {
        $install = $this->manual('Installing the gate', 'gate', 'install');
        $permalinks = $this->service(Permalinks::class);

        foreach (['a/../b', 'a/./b', '..', 'a/', "a\0b", "a\nb", 'a?b', 'a#b', 'a//b'] as $path) {
            try {
                $permalinks->path($install->with(['fields' => [...$install->fields, 'path' => $path]]));
                self::fail(\sprintf('"%s" is refused.', addcslashes($path, "\0..\37")));
            } catch (\LogicException $e) {
                self::assertStringContainsString('ManualUrls gave "/manuals/gate/'.addcslashes($path, "\0..\37\177").'" as the path of', $e->getMessage());
            }
        }
        self::assertSame('/manuals/gate/a.b/..c/.d', $permalinks->path($install->with(['fields' => [...$install->fields, 'path' => 'a.b/..c/.d']])), 'Dots inside a segment are fine.');
    }

    public function testAnItemTakenOffTheSiteHasNoUrl(): void
    {
        $install = $this->manual('Installing the gate', 'gate', 'install');
        $install = $this->service(ContentWriter::class)->update(new UpdateContent($install->id, $install->version)->hasPage(false));

        $this->expectException(NoPageException::class);
        $this->service(Permalinks::class)->path($install);
    }

    private function manual(string $title, string $product, string $path): Content
    {
        return $this->content('manual', $title)->fields(['product' => $product, 'path' => $path])->published()->create();
    }

    /**
     * @return list<string>
     */
    private function sitemap(): array
    {
        $this->service(Permalinks::class)->reset();

        return array_map(static fn (PublicUrl $url): string => $url->path, array_merge(...array_values($this->service(PublicUrls::class)->all())));
    }

    private function sitemapQueries(): int
    {
        $log = $this->service(QueryLog::class);
        $log->start();
        try {
            $this->sitemap();
        } finally {
            $queries = $log->stop();
        }

        return \count($queries);
    }
}
