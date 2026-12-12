<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Quire\Admin\Content\ItemVersions;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\ContentWriter;
use Quire\Content\ManagedContent;
use Quire\Permission\Permissions;
use Quire\Permission\SiteRoles;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Quire\User\User;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Items that are versions of one another, e.g. a manual of each release: the admin's search shows each thing
 * once, and an item's page links its other versions.
 */
final class ItemVersionsTest extends ExtensionTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-fixture-managed', 'quire-fixture-hello'];

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testAThingsVersionsAreOneResultWithTheNewestsNumber(): void
    {
        $gate = $this->tool('Gate');
        $this->manual($gate, '0.9.0', 'menu', '2026-09-01');
        $newest = $this->manual($gate, '0.10.0', 'menu', '2026-10-01', latest: true);
        // Published later, but not the newest: that's the extension's to say
        $this->manual($gate, '0.11.0-rc.1', 'menu', '2026-11-01');
        $this->signIn('admin');

        self::assertSame([['Admin menu', 'Manual · Gate · v0.10.0', '/admin/content/manual/'.$newest->id]], $this->found('menu'));
    }

    public function testTwoThingsWithOneTitleReadDifferently(): void
    {
        [$gate, $id] = [$this->tool('Gate'), $this->tool('Id')];
        $this->manual($gate, '1.0', 'menu', '2026-09-01', latest: true);
        $this->manual($id, '1.0', 'menu', '2026-09-01', latest: true);
        $this->manual($id, '1.0', 'guide/menu', '2026-09-01', latest: true);
        $this->signIn('admin');

        $details = array_column($this->found('menu'), 1);
        sort($details);
        self::assertSame(['Manual · Gate · v1.0', 'Manual · Id · v1.0 · guide/menu', 'Manual · Id · v1.0 · menu'], $details, 'Their tool tells them apart, and for one tool\'s, their path.');
    }

    public function testAThingWhoseNewestVersionDoesntMatchIsFoundByAnOlderOne(): void
    {
        $gate = $this->tool('Gate');
        $this->manual($gate, '1.0', 'setup', '2026-09-01', title: 'Install with apt');
        $this->manual($gate, '1.1', 'setup', '2026-10-01', title: 'Install with apt');
        $this->manual($gate, '1.2', 'setup', '2026-11-01', title: 'Set up', latest: true);
        $this->signIn('admin');

        self::assertSame([['Install with apt', 'Manual · Gate · v1.1']], array_map(static fn (array $found): array => \array_slice($found, 0, 2), $this->found('apt')));
    }

    public function testWithoutANewestOrWithSeveralTheLastPublishedCounts(): void
    {
        $gate = $this->tool('Gate');
        $this->manual($gate, '1.1', 'dropped', '2026-10-01', title: 'Dropped menu');
        $this->manual($gate, '1.0', 'dropped', '2026-09-01', title: 'Dropped menu');
        $this->manual($gate, '2.0', 'twice', '2026-09-01', title: 'Twice menu', latest: true);
        $this->manual($gate, '2.1', 'twice', '2026-10-01', title: 'Twice menu', latest: true);
        $same = [$this->manual($gate, '3.0', 'tie', '2026-09-01', title: 'Tied menu'), $this->manual($gate, '3.1', 'tie', '2026-09-01', title: 'Tied menu')];
        $this->signIn('admin');

        $found = array_column($this->found('menu'), 1, 0);
        ksort($found);
        $last = strcmp($same[0]->id, $same[1]->id) > 0 ? 'v3.0' : 'v3.1';
        self::assertSame(['Dropped menu' => 'Manual · Gate · v1.1', 'Tied menu' => 'Manual · Gate · '.$last, 'Twice menu' => 'Manual · Gate · v2.1'], $found);
    }

    public function testVersionsOfOneThingDontCrowdOutTheOthers(): void
    {
        $gate = $this->tool('Gate');

        foreach (range(1, 7) as $n) {
            foreach (range(1, 5) as $version) {
                $this->manual($gate, '1.'.$version, 'page-'.$n, '2026-0'.$version.'-01', title: 'Menu '.$n, latest: 5 === $version);
            }
        }
        $this->signIn('admin');

        $found = $this->found('menu');
        self::assertCount(6, $found);
        self::assertCount(6, array_unique(array_column($found, 0)), 'Six things, not two of them three times.');
    }

    public function testAThingOnlyOlderVersionsHaveIsFoundBesideThingsWithALongHistory(): void
    {
        $gate = $this->tool('Gate');
        $retired = $this->manual($gate, '0.1', 'retired', '2025-01-01', title: 'Retired menu');

        foreach (range(1, 5) as $n) {
            foreach (range(1, 12) as $version) {
                $this->manual($gate, '1.'.$version, 'page-'.$n, \sprintf('2026-%02d-01', $version), title: 'Menu '.$n, latest: 12 === $version);
            }
        }
        $this->signIn('admin');

        $found = $this->found('menu');
        self::assertCount(6, $found);
        self::assertContains(['Retired menu', 'Manual · Gate · v0.1', '/admin/content/manual/'.$retired->id], $found);
    }

    public function testThingsWithoutANewestDontCrowdEachOtherOut(): void
    {
        $gate = $this->tool('Gate');
        // Only its text matches, so it ranks after those whose title does
        $retired = $this->manual($gate, '0.1', 'retired', '2025-01-01', title: 'Retired', body: 'The menu.');

        foreach (range(1, ItemVersions::OLDER_READ + 1) as $version) {
            $this->manual($gate, '1.'.$version, 'dropped', '2026-01-01', title: 'Dropped menu');
        }

        $first = $this->service(ContentRepository::class)->query('manual')->withoutVisibilityScope()->search('menu', prefix: true)->limit(ItemVersions::OLDER_READ)->get();
        self::assertNotContains($retired->id, array_column($first, 'id'), 'One read doesn\'t reach it.');

        $this->signIn('admin');
        self::assertSame(['Dropped menu', 'Retired'], array_column($this->found('menu'), 0));
    }

    public function testNoPathEqualsAnEmptyOne(): void
    {
        $gate = $this->tool('Gate');
        $this->manual($gate, '1.0', null, '2026-09-01');
        $home = $this->manual($gate, '1.1', '', '2026-10-01', latest: true);
        $this->signIn('admin');

        self::assertSame(['Manual · Gate · v1.1'], array_column($this->found('menu'), 1));
        self::assertSame(['v1.1', 'v1.0'], $this->versions($home));
    }

    public function testAnItemWithoutItsThingStandsAlone(): void
    {
        [$gate, $id] = [$this->tool('Gate'), $this->tool('Id')];
        $a = $this->manual($gate, '1.0', 'menu', '2026-09-01', latest: true);
        $this->manual($id, '2.0', 'menu', '2026-09-01', latest: true);

        // Deleting a tool for good takes the links to it off its manuals
        $this->service(ManagedContent::class)->write('quire-fixture-managed', function () use ($gate, $id): void {
            foreach ([$gate, $id] as $tool) {
                $this->service(ContentWriter::class)->trash($tool->id, $tool->version);
                $this->service(ContentWriter::class)->purge($tool->id);
            }
        });
        $this->signIn('admin');

        $details = array_column($this->found('menu'), 1);
        sort($details);
        self::assertSame(['Manual · v1.0', 'Manual · v2.0'], $details, 'Two tools\' manuals, not two versions of one.');
        self::assertSame([], $this->versions($a));
    }

    public function testAToolThePersonMayNotSeeIsntNamed(): void
    {
        $secret = $this->content('page', 'Unannounced tool')->create();
        $other = $this->content('page', 'Unannounced too')->create();
        $this->manual($secret, '1.0', 'menu', '2026-09-01', latest: true);
        $this->manual($other, '1.0', 'other-menu', '2026-09-01', latest: true);

        $this->signIn('admin');
        self::assertStringContainsString('Unannounced tool', implode(' ', array_column($this->found('menu'), 1)), 'An admin sees the pages.');

        $this->signIn($this->manualsOnly());
        $details = array_column($this->found('menu'), 1);
        sort($details);
        self::assertSame(['Manual · v1.0 · menu', 'Manual · v1.0 · other-menu'], $details, 'Not named, and still told apart.');
    }

    public function testAThingOfATypeThePersonMayNotListIsntNamed(): void
    {
        // A managed type's items aren't narrowed to a person's own: only the right to list the type guards them
        $secret = $this->service(ManagedContent::class)->write('quire-fixture-managed', fn (): Content => $this->content('synced_doc', 'Unannounced tool')->create());
        $this->manual($secret, '1.0', 'menu', '2026-09-01', latest: true);

        $this->signIn('admin');
        self::assertSame(['Manual · Unannounced tool · v1.0'], array_column($this->found('menu'), 1));

        $this->signIn($this->manualsOnly());
        self::assertSame(['Manual · v1.0'], array_column($this->found('menu'), 1));
    }

    public function testAnItemsPageSaysWhenItHasMoreVersionsThanItLists(): void
    {
        $gate = $this->tool('Gate');
        $item = $this->manual($gate, '2.0', 'menu', '2026-02-01', latest: true);

        foreach (range(2, ItemVersions::LISTED) as $version) {
            $this->manual($gate, '1.'.$version, 'menu', '2026-01-01');
        }
        $this->signIn('admin');

        self::assertCount(ItemVersions::LISTED, $this->versions($item));
        self::assertSelectorNotExists('.item-versions .q-help', 'Every version is listed.');

        $this->manual($gate, '0.1', 'menu', '2025-01-01');
        $versions = $this->versions($item);
        self::assertCount(ItemVersions::LISTED, $versions);
        self::assertNotContains('v0.1', $versions, 'The first published is left out.');
        self::assertSelectorTextSame('.item-versions .q-help', 'The last 50 published. The others are in the list.');
    }

    public function testAnItemsPageLinksItsOtherVersions(): void
    {
        $gate = $this->tool('Gate');
        $old = $this->manual($gate, '1.0', 'menu', '2026-09-01');
        $new = $this->manual($gate, 'next', 'menu', '2026-10-01', latest: true);
        $single = $this->manual($gate, '1.0', 'single', '2026-09-01');
        $this->manual($this->tool('Id'), '7.0', 'menu', '2026-10-01');
        $this->signIn('admin');

        self::assertSame(['next', 'v1.0'], $this->versions($old), 'The last published first, and no other tool\'s.');
        $page = $this->client->getCrawler();
        self::assertSame('/admin/content/manual/'.$new->id, $page->filter('.item-versions a')->attr('href'));
        self::assertSame('v1.0', $page->filter('.item-versions a[aria-current=page]')->text());
        self::assertSame([], $this->versions($single), 'Nothing to list for the only version.');
    }

    /**
     * @return list<array{string, string, string}> Each content result's title, detail and address
     */
    private function found(string $words): array
    {
        $page = $this->client->request('GET', '/admin/find?q='.rawurlencode($words));
        self::assertResponseIsSuccessful();

        return $page->filter('#found-content + ul a')->each(static fn (Crawler $a): array => [$a->filter('.intent-found__label')->text(), $a->filter('.q-meta')->text(), (string) $a->attr('href')]);
    }

    /**
     * @return list<string> The versions the item's page lists
     */
    private function versions(Content $item): array
    {
        $page = $this->client->request('GET', '/admin/content/manual/'.$item->id);
        self::assertResponseIsSuccessful();

        return $page->filter('.item-versions a')->each(static fn (Crawler $a): string => $a->text());
    }

    /**
     * Someone who sees the manuals in the admin, and no other content.
     */
    private function manualsOnly(): User
    {
        $this->service(SiteRoles::class)->create('manuals', 'Manuals');
        $this->service(Permissions::class)->grant('manuals', ['quire.admin.access', 'content.manual.view_drafts']);

        return $this->createUser('Sam', ['manuals']);
    }

    private function tool(string $title): Content
    {
        return $this->content('page', $title)->published()->create();
    }

    private function manual(Content $tool, string $release, ?string $path, string $published, string $title = 'Admin menu', bool $latest = false, string $body = ''): Content
    {
        return $this->service(ManagedContent::class)->write('quire-fixture-managed', fn (): Content => $this->content('manual', $title)->body($body)->fields(['tool' => $tool->id, 'release' => $release, 'path' => $path, 'latest' => $latest])->published(new \DateTimeImmutable($published))->create());
    }
}
