<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Quire\Action\Actions;
use Quire\Action\Exception\ActionDeniedException;
use Quire\Audit\AuditUndo;
use Quire\Content\Content;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Quire\Theme\Navigation\Menu\InvalidMenuException;
use Quire\Theme\Navigation\Menu\Menus;
use Quire\Theme\Navigation\Menu\MenuTree;
use Quire\Theme\Navigation\Menu\StaleMenuException;
use Quire\Theme\Navigation\Navigation;
use Quire\Theme\Navigation\NavigationItem;
use Quire\User\Role;
use Quire\User\User;
use Quire\User\UserWriter;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The site's menus: the default theme draws a header and a footer, which show the top-level pages until
 * someone publishes them; a published menu goes to items (in the page's language), lists and links,
 * leaves out what visitors can't see, and can be undone from the audit log; its draft is shared, and only
 * whoever may change menus sees it before it's published.
 */
final class NavigationMenusTest extends ExtensionTestCase
{
    #[\Override]
    protected static ?string $theme = 'quire-theme-default';

    #[\Override]
    protected static array $extensions = ['quire-admin'];

    private User $ada;

    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ada = $this->createUser('Ada', [Role::ADMIN]);
        $this->actAs($this->ada);
    }

    public function testMenusNeverPublishedShowTheTopLevelPages(): void
    {
        $this->content('page', 'About')->published()->create();

        self::assertSame(['About'], $this->titles($this->items()), 'The header, the theme\'s main menu.');
        self::assertSame(['About'], $this->titles($this->items('footer')));
        self::assertSame([], $this->items('sidebar'), 'Not a menu the theme draws.');

        $crawler = $this->client->request('GET', '/');
        self::assertSame(['About'], $crawler->filter('.qd-site-nav > ul > li > a')->each(static fn ($link): string => $link->text()));
        self::assertSame(['About'], $this->footer($crawler), 'Today\'s footer, until its menu is published.');
    }

    public function testAPublishedMenuGoesToItemsListsAndLinksOnTwoLevels(): void
    {
        $about = $this->content('page', 'About')->published()->create();
        $team = $this->content('page', 'Team')->parent($about)->published()->create();
        $this->content('page', 'Contact')->published()->create();
        $this->publish('header', [
            ['target' => ['content' => $about->id], 'children' => [
                ['target' => ['url' => '/visit'], 'title' => 'Visiting us in Ohrid'],
                ['target' => ['content' => $team->id], 'title' => 'Our team'],
            ]],
            ['target' => ['list' => 'post']],
            ['target' => ['url' => 'https://example.org/map'], 'title' => 'Map'],
        ]);

        $items = $this->items('header', $team);
        self::assertSame(['About', 'Posts', 'Map'], $this->titles($items), 'An item\'s own title, a list\'s name, a link\'s; not Contact.');
        self::assertSame(['Visiting us in Ohrid', 'Our team'], $this->titles($items[0]->children));
        self::assertSame(['section', false, false], array_map(static fn (NavigationItem $item): string|false => $item->current, $items), 'About leads to the page shown.');
        self::assertSame('page', $items[0]->children[1]->current);
        self::assertSame([$this->service(\Quire\Content\Permalink\Permalinks::class)->listingUrl('post'), true, false], [$items[1]->url, $items[2]->external, $items[0]->children[0]->external]);

        $crawler = $this->client->request('GET', '/about');
        self::assertSame('Pages under About', $crawler->filter('.qd-nav-parent summary .visually-hidden')->text(), 'Its links under it open from a button beside it.');
        self::assertSame(['Visiting us in Ohrid', 'Our team'], $crawler->filter('.qd-nav-sub a')->each(static fn ($link): string => $link->text()));
        self::assertSame('page', $crawler->filter('.qd-site-nav > ul > li > a')->first()->attr('aria-current'));
        self::assertStringContainsString('(another site)', $crawler->filter('.qd-site-nav a[href="https://example.org/map"]')->text());
        self::assertSame(['About', 'Contact'], $this->footer($crawler), 'The footer is a menu of its own.');
    }

    public function testWhatVisitorsCantSeeMakesWayForWhatIsUnderIt(): void
    {
        $draft = $this->content('page', 'Plans')->create();
        $trashed = $this->content('page', 'Old')->published()->create();
        $this->publish('header', [
            ['target' => ['content' => $draft->id], 'children' => [['target' => ['url' => '/visit'], 'title' => 'Visit']]],
            ['target' => ['content' => $trashed->id]],
        ]);
        $this->service(\Quire\Content\ContentWriter::class)->trash($trashed->id, $trashed->version);

        self::assertSame(['Visit'], $this->titles($this->items()), 'The draft\'s entry is left out and its link takes its place; the trashed item is left out.');
        self::assertSame(['Plans', 'Old'], array_map(static fn (\Quire\Theme\Navigation\Menu\MenuItem $item): ?string => $item->seenTitle, $this->service(Menus::class)->find('header')->published->items ?? []), 'Their titles are kept, to name them in the editor.');
    }

    public function testAnItemShowsInThePagesLanguage(): void
    {
        $about = $this->content('page', 'About')->published()->create();
        $mk = $this->content('page', 'За нас')->locale('mk')->translationOf($about)->published()->create();
        $de = $this->content('page', 'Über uns')->locale('de')->translationOf($about)->create();
        $this->publish('header', [['target' => ['content' => $about->id]]]);

        self::assertSame(['За нас'], $this->titles($this->items('header', locale: 'mk')));
        self::assertSame('/za-nas', parse_url($this->items('header', locale: 'mk')[0]->url, \PHP_URL_PATH));
        self::assertSame(['About'], $this->titles($this->items('header', locale: 'de')), 'Its translation isn\'t published: the item itself.');
        self::assertSame(['About'], $this->titles($this->items('header', locale: 'fr')), 'No translation: the item itself.');

        $this->publish('header', [['target' => ['content' => $mk->id], 'title' => 'Home']]);
        self::assertSame(['Home'], $this->titles($this->items('header', locale: 'en')), 'A title the menu gives is kept.');
        self::assertSame($about->id, $this->items('header', locale: 'en')[0]->content?->id, 'An item in another language stands for its translation in this one.');
        self::assertNotSame($de->id, $this->items('header', locale: 'de')[0]->content?->id);
    }

    public function testAMenuPublishedEmptyStaysEmpty(): void
    {
        $this->content('page', 'About')->published()->create();
        $this->publish('footer', []);

        self::assertSame([], $this->items('footer'));
        self::assertSame(['About'], $this->titles($this->items('header')), 'The header was never published.');
        self::assertSame([], $this->footer($this->client->request('GET', '/')), 'No "Pages" in the footer.');
    }

    public function testPublishingIsOneAuditedWriteUndoneByPublishingWhatWasThere(): void
    {
        $undo = $this->service(AuditUndo::class);
        $this->publish('header', [['target' => ['url' => '/a'], 'title' => 'A']]);
        $first = $this->assertAudited('navigation.published', 'header');
        self::assertNull($first->details['from'] ?? null);

        $this->publish('header', [['target' => ['url' => '/a'], 'title' => 'A']]);
        self::assertCount(1, $this->audited('navigation.published'), 'The same menu again publishes nothing.');

        $this->publish('header', [['target' => ['url' => '/b'], 'title' => 'B']]);
        $second = $this->assertAudited('navigation.published', 'header');
        self::assertNull($undo->plan($first), 'Not what a later publish built on.');

        $plan = $undo->undo($second);
        self::assertSame('navigation.publish', $plan->action);
        self::assertSame(['A'], $this->titles($this->items()));
        $back = $this->assertAudited('navigation.published', 'header');
        self::assertNotSame($second->id, $back->id, 'The undo is recorded as a publish of its own.');
        self::assertSame('B', MenuTree::fromArray($back->details['from'] ?? null)->items[0]->title);

        // The first publish, undone: the theme's default again.
        $this->publish('footer', [['target' => ['url' => '/c'], 'title' => 'C']]);
        $undo->undo($this->audited('navigation.published', 'footer')[0]);
        self::assertNull($this->service(Menus::class)->find('footer')?->published);
    }

    public function testOnlyWhoMayChangeTheMenusPublishesThem(): void
    {
        $this->actAs($this->createUser('Kim', [Role::EDITOR]));

        $this->expectException(ActionDeniedException::class);
        $this->expectExceptionMessageIsOrContains('Changing the site\'s menus takes the right to manage them');
        $this->publish('header', []);
    }

    public function testAMenuIsCheckedAgainstWhatItGoesToAndTheTheme(): void
    {
        $menus = $this->service(Menus::class);
        $link = static fn (string $title, array $children = []): array => ['target' => ['url' => '/'.strtolower($title)], 'title' => $title, 'children' => $children];

        foreach ([
            'deeper than the theme draws it' => ['footer', [$link('A', [$link('B')])], 'The theme in use draws the Footer menu 1 level deep, and this one is 2 levels deep.'],
            'an item that doesn\'t exist' => ['header', [['target' => ['content' => '7c0e2b8a-1d3f-4e5a-9b6c-8d7e6f5a4b3c']]], 'No item has the ID'],
            'a type that doesn\'t exist' => ['header', [['target' => ['list' => 'recipe']]], 'No content type is called "recipe".'],
            'a name that isn\'t one' => ['Header', [], 'isn\'t a menu\'s name'],
        ] as $case => [$menu, $tree, $message]) {
            try {
                $menus->checked($menu, MenuTree::fromArray($tree));
                self::fail('Refused: '.$case);
            } catch (InvalidMenuException $e) {
                self::assertStringContainsString($message, $e->getMessage(), $case);
            }
        }
    }

    public function testTheDraftIsSharedAndEachChangeIsUndoneByWhoeverMadeIt(): void
    {
        $menus = $this->service(Menus::class);
        $bob = $this->createUser('Bob', [Role::ADMIN]);
        $a = MenuTree::fromArray([['target' => ['url' => '/a'], 'title' => 'A']]);
        $ab = MenuTree::fromArray([...$a->toArray()['items'], ['target' => ['url' => '/b'], 'title' => 'B']]);

        $saved = $menus->saveDraft('header', $a, 0, $this->ada->id);
        self::assertSame(1, $saved->version);

        try {
            $menus->saveDraft('header', $ab, 0, $bob->id);
            self::fail('A change made on an older version is refused.');
        } catch (StaleMenuException $e) {
            self::assertStringContainsString('nothing was saved', $e->getMessage());
        }

        $menus->saveDraft('header', $ab, 1, $bob->id);

        try {
            $menus->undo('header', $this->ada->id);
            self::fail('Ada can\'t take back Bob\'s change.');
        } catch (StaleMenuException $e) {
            self::assertSame('Someone changed this menu after you: undo isn\'t possible here.', $e->getMessage());
        }

        self::assertSame(['A'], array_map(static fn (\Quire\Theme\Navigation\Menu\MenuItem $item): ?string => $item->title, $menus->undo('header', $bob->id)->draft->items ?? []));
        self::assertNull($menus->undo('header', $this->ada->id)?->draft, 'Before Ada\'s change there was no draft.');
        self::assertNull($menus->undo('header', $this->ada->id), 'Nothing more to undo.');
        self::assertNull($menus->find('header')?->published, 'Drafts are never what visitors see.');
    }

    public function testPublishingTheDraftIsDoneWithItAndUndoingThatKeepsALaterDraft(): void
    {
        $menus = $this->service(Menus::class);
        $menus->saveDraft('header', MenuTree::fromArray([['target' => ['url' => '/a'], 'title' => 'A']]), 0, $this->ada->id);
        $draft = $menus->find('header')?->draft;
        self::assertInstanceOf(MenuTree::class, $draft);
        $this->publish('header', $draft->toArray()['items']);

        $menu = $menus->find('header');
        self::assertNull($menu?->draft);
        self::assertSame(0, $menu?->undoable, 'What was published can be undone from the audit log, not the draft.');

        $menus->saveDraft('header', MenuTree::fromArray([['target' => ['url' => '/c'], 'title' => 'C']]), $menu->version, $this->ada->id);
        $this->service(AuditUndo::class)->undo($this->audited('navigation.published')[0]);
        self::assertNull($menus->find('header')?->published);
        self::assertSame('C', $menus->find('header')?->draft?->items[0]->title, 'A draft begun since is kept.');
    }

    public function testOnlyWhoMayChangeTheMenusPreviewsTheirDraftsAndOnlyWhileTheyMay(): void
    {
        $menus = $this->service(Menus::class);
        $this->publish('header', [['target' => ['url' => '/live'], 'title' => 'Live']]);
        $menus->saveDraft('header', MenuTree::fromArray([['target' => ['url' => '/next'], 'title' => 'Next']]), (int) $menus->find('header')?->version, $this->ada->id);

        $this->signIn($this->ada);
        $this->client->request('POST', '/_quire/navigation-preview', ['_token' => $this->csrfToken('quire_navigation_preview'), 'back' => '/']);
        self::assertResponseRedirects('/', 303);

        $crawler = $this->client->request('GET', '/');
        self::assertSame(['Next'], $crawler->filter('.qd-site-nav > ul > li > a')->each(static fn ($link): string => $link->text()));
        self::assertSelectorTextContains('.quire-navigation-preview', 'You’re previewing the menus’ drafts: only you see them.');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        // Once Ada may not change menus, the drafts are gone from her pages at once.
        $this->createUser('Bob', [Role::ADMIN]);
        $this->service(UserWriter::class)->setRoles($this->ada->id, [Role::EDITOR]);
        $crawler = $this->client->request('GET', '/');
        self::assertSame(['Live'], $crawler->filter('.qd-site-nav > ul > li > a')->each(static fn ($link): string => $link->text()));
        self::assertSelectorNotExists('.quire-navigation-preview');

        $this->client->request('POST', '/_quire/navigation-preview', ['_token' => $this->csrfToken('quire_navigation_preview')]);
        self::assertResponseStatusCodeSame(403);

        $this->signIn('admin');
        $crawler = $this->client->request('GET', '/');
        self::assertSame(['Live'], $crawler->filter('.qd-site-nav > ul > li > a')->each(static fn ($link): string => $link->text()), 'Another admin sees what\'s published until they preview.');
    }

    public function testAMenuTheThemeDoesntDrawIsKept(): void
    {
        $this->publish('sidebar', [['target' => ['url' => '/a'], 'title' => 'A']]);
        $this->publish('header', [['target' => ['url' => '/b'], 'title' => 'B']]);
        $menus = $this->service(Menus::class);

        self::assertSame(['sidebar'], array_map(static fn (\Quire\Theme\Navigation\Menu\StoredMenu $menu): string => $menu->name, $menus->notShownBy(null)));
        self::assertSame(['header', 'sidebar'], array_map(static fn (\Quire\Theme\Navigation\Menu\StoredMenu $menu): string => $menu->name, $menus->notShownBy('quire-fixture-orphan')), 'A theme that draws no menus.');
        self::assertSame([], $this->items('sidebar'));
    }

    public function testTheFirstChangesOfAMenuWaitForEachOther(): void
    {
        /** @var array{driver: 'pdo_pgsql', host: string, port: int, user: string, password: string, dbname: string} $params */
        $params = $this->service(Connection::class)->getParams();
        $other = DriverManager::getConnection($params);
        $menus = $this->service(Menus::class);
        $header = MenuTree::fromArray([['target' => ['url' => '/a'], 'title' => 'A']]);

        foreach (['a draft' => fn () => $menus->saveDraft('header', $header, 0, $this->ada->id), 'a publish' => fn () => $menus->publish('header', $header, $this->ada->id)] as $change => $first) {
            // Someone else's first change, not committed yet: a first change from here waits for it
            $other->beginTransaction();
            $other->executeStatement("SET LOCAL lock_timeout = '100ms'");
            $this->service(Connection::class)->beginTransaction();

            try {
                $first();

                try {
                    $other->executeStatement('INSERT INTO quire.navigation_menu (name) VALUES (?) ON CONFLICT (name) DO NOTHING', ['header']);
                    self::fail('Didn\'t wait: '.$change);
                } catch (DriverException $e) {
                    self::assertSame('55P03', $e->getSQLState(), $change);
                }
            } finally {
                $other->rollBack();
                $this->service(Connection::class)->rollBack();
            }
        }

        // And the row is there to lock before its version is read
        $statements = $this->statementsOf(fn () => $menus->saveDraft('header', $header, 0, $this->ada->id));
        $claim = array_find_key($statements, static fn (string $sql): bool => str_contains($sql, 'ON CONFLICT (name) DO NOTHING'));
        $lock = array_find_key($statements, static fn (string $sql): bool => str_contains($sql, 'FOR UPDATE'));
        self::assertNotNull($claim);
        self::assertNotNull($lock);
        self::assertLessThan($lock, $claim);

        $menus->saveDraft('header', $header, 0, $this->ada->id);
        $this->expectException(StaleMenuException::class);
        $menus->saveDraft('header', $header, 0, $this->ada->id);
    }

    public function testUndoingAPublishTheThemeDrawsLessDeepSaysWhy(): void
    {
        // Published under a theme that drew the footer two levels deep
        $this->service(Connection::class)->executeStatement("INSERT INTO quire.navigation_menu (name, published) VALUES ('footer', ?)", [json_encode(['v' => 1, 'items' => [['id' => 'a', 'target' => ['url' => '/a'], 'title' => 'A', 'children' => [['id' => 'b', 'target' => ['url' => '/b'], 'title' => 'B']]]]], \JSON_THROW_ON_ERROR)]);
        $this->publish('footer', [['target' => ['url' => '/c'], 'title' => 'C']]);

        $this->expectException(InvalidMenuException::class);
        $this->expectExceptionMessageIsOrContains('The theme in use draws the Footer menu 1 level deep, and this one is 2 levels deep.');
        $this->service(AuditUndo::class)->undo($this->assertAudited('navigation.published', 'footer'));
    }

    public function testAPublishIsUndoneFromTheAdminNotTheConsole(): void
    {
        $this->publish('header', [['target' => ['url' => '/a'], 'title' => 'A']]);
        $entry = $this->assertAudited('navigation.published', 'header');
        $this->service(TokenStorageInterface::class)->setToken(null);
        $application = new Application(self::$kernel ?? throw new \LogicException('No kernel.'));
        $undo = new CommandTester($application->find('quire:audit:undo'));

        // Nobody is signed in at the console, and changing the menus takes the right to
        self::assertSame(1, $undo->execute(['entry' => $entry->id]));
        self::assertStringContainsString('Changing the site\'s menus takes the right to manage them', $undo->getDisplay());
        self::assertStringContainsString('A publish is undone from the admin\'s Activity page', $application->find('quire:navigation:publish')->getHelp());
    }

    public function testTheConsolePublishesAMenuFromAFileOrTheDraft(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'menu');
        file_put_contents($file, '[{"target": {"url": "/visit"}, "title": "Visit"}]');
        // Whoever runs the console runs the site: nobody is signed in.
        $this->service(TokenStorageInterface::class)->setToken(null);
        $command = new CommandTester(new Application(self::$kernel ?? throw new \LogicException('No kernel.'))->find('quire:navigation:publish'));

        self::assertSame(0, $command->execute(['menu' => 'header', '--file' => $file]));
        self::assertStringContainsString('The menu "header" is published, with 1 entry.', $command->getDisplay());
        self::assertNull($this->assertAudited('navigation.published', 'header')->actorId, 'Recorded, by nobody signed in.');
        self::assertSame(0, $command->execute(['menu' => 'header', '--file' => $file]));
        self::assertStringContainsString('Nothing to publish', $command->getDisplay());
        self::assertSame(1, $command->execute(['menu' => 'header', '--draft' => true]));
        self::assertStringContainsString('The menu "header" has no draft.', $command->getDisplay());
        self::assertSame(0, $command->execute(['menu' => 'header', '--default' => true]));
        self::assertNull($this->service(Menus::class)->find('header')?->published);
        unlink($file);

        $show = new CommandTester(new Application(self::$kernel ?? throw new \LogicException('No kernel.'))->find('quire:navigation:show'));
        self::assertSame(0, $show->execute([]));
        self::assertStringContainsString('the theme\'s default (top-level pages)', $show->getDisplay());
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function publish(string $menu, array $items): void
    {
        $this->service(Actions::class)->run('navigation.publish', ['menu' => $menu, 'tree' => $items]);
    }

    /**
     * @return list<NavigationItem>
     */
    private function items(?string $menu = null, ?Content $shown = null, ?string $locale = null): array
    {
        $navigation = $this->service(Navigation::class);
        $requests = $this->service(RequestStack::class);
        $request = Request::create($shown instanceof Content ? '/'.$shown->path : '/');
        $request->setLocale($locale ?? 'en');

        if ($shown instanceof Content) {
            $request->attributes->set(Navigation::CONTENT_ATTRIBUTE, $shown);
        }

        $navigation->reset();
        $requests->push($request);

        try {
            return $navigation->items($menu);
        } finally {
            $requests->pop();
            $navigation->reset();
        }
    }

    /**
     * @return list<string> The links under the footer's "Pages"
     */
    private function footer(\Symfony\Component\DomCrawler\Crawler $page): array
    {
        return $page->filterXPath('//footer[contains(@class, "qd-site-footer")]//div[h2 = "Pages"]//a')->each(static fn ($link): string => $link->text());
    }

    /**
     * @param list<NavigationItem> $items
     *
     * @return list<string>
     */
    private function titles(array $items): array
    {
        return array_map(static fn (NavigationItem $item): string => $item->title, $items);
    }

    /**
     * What a change runs on the database, then undone.
     *
     * @return list<string>
     */
    private function statementsOf(\Closure $write): array
    {
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();
        $this->service(Connection::class)->beginTransaction();

        try {
            $write();
        } finally {
            $this->service(Connection::class)->rollBack();
        }

        $statements = [];

        foreach ($holder->getData()['default'] ?? [] as $query) {
            $statements[] = \is_string($query['sql'] ?? null) ? ltrim($query['sql']) : '';
        }

        return $statements;
    }

    private function actAs(User $user): void
    {
        $this->service(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }
}
