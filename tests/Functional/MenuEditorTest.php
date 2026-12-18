<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Quire\Content\ContentWriter;
use Quire\Content\Status;
use Quire\Permission\Permissions;
use Quire\Testing\AdminTestCase;
use Quire\Testing\Database\QueryLog;
use Quire\Testing\TestInstallation;
use Quire\Theme\Navigation\Menu\Menus;
use Quire\Theme\Navigation\Menu\MenuTree;
use Quire\User\Role;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Site › Navigation menu, without a script: the default theme's header and footer edited in a shared
 * draft (add, change, move four ways, remove, undo), entries whose page visitors can't see flagged,
 * previewed and published through the action, the publish undone; only by whoever may change menus.
 */
final class MenuEditorTest extends AdminTestCase
{
    #[\Override]
    protected static ?string $theme = 'quire-theme-default';

    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testAnEntryAddedUnderAnotherIsPublishedAndUndone(): void
    {
        $this->signIn('admin');
        $about = $this->content('page', 'About')->published()->create();
        $this->content('page', 'Contact')->published()->create();

        $page = $this->client->request('GET', '/admin/navigation');
        self::assertResponseIsSuccessful();
        self::assertSame('Header menu', trim($page->filter('#menu-heading')->text()));
        self::assertSame(['About', 'Contact'], $this->names($page), 'Never published: the top-level pages the site shows.');
        self::assertStringContainsString('Until this menu is first published', $page->filter('.menu-editor__tree')->text());
        self::assertSame(['Header', 'Footer'], $page->filter('.menu-editor__menu > :first-child')->each(static fn (Crawler $menu): string => $menu->text()));

        $page = $this->client->request('GET', '/admin/navigation/header?item=new&goes=url');
        $this->client->submit($page->filter('#menu-form')->selectButton('Add')->form(['url' => '/visit', 'title' => 'Visiting us in Ohrid', 'under' => $about->id]));
        self::assertResponseRedirects();
        $page = $this->client->followRedirect();

        self::assertNotice('success', 'Visiting us in Ohrid: position 1 of 1, under About. Not published yet.');
        self::assertSame(['About', 'Visiting us in Ohrid', 'Contact'], $this->names($page));
        self::assertSame('draft: 1 change', $page->filter('#menu-heading .q-tag')->text());
        $row = $page->filter('.menu-tree__level .menu-row');
        self::assertSame('Visiting us in Ohrid, /visit', $row->attr('aria-label'));
        self::assertSame('', $row->attr('autofocus'), 'Focus on the entry added.');
        self::assertSame(['About', 'Contact'], $this->siteHeader(), 'Not on the site before it\'s published.');

        $this->client->submit($page->selectButton('Publish the menu')->form());
        $page = $this->client->followRedirect();

        self::assertSame('Header is published: visitors see it now.', $page->filter('.q-undo span')->text());
        self::assertSame('', $page->filter('#menu-heading')->attr('autofocus'), 'Focus on the menu\'s heading.');
        self::assertSame('published', $page->filter('#menu-heading .q-tag')->text());
        $entry = $this->assertAudited('navigation.published', 'header');
        self::assertSame(['About', 'Visiting us in Ohrid', 'Contact'], $this->siteHeader());

        $this->client->submit($page->filter('.q-undo')->form());
        $this->client->followRedirect();
        self::assertNotice('success', 'Undone.');
        self::assertSame(['About', 'Contact'], $this->siteHeader(), 'The theme\'s default again.');
        self::assertNotSame($entry->id, $this->assertAudited('navigation.published', 'header')->id, 'The undo is a publish of its own.');
    }

    public function testEveryMoveWorksWithoutAScriptAndUpAndBackCountsNothing(): void
    {
        $this->signIn('admin');
        $this->publishLinks(['A', 'B', 'C']);

        $this->move('C', 'Up');
        self::assertNotice('success', 'C: position 2 of 3, top level. Not published yet.');
        self::assertSame(['A', 'C', 'B'], $this->names($this->editor()));
        self::assertSame('draft: 1 change', $this->editor()->filter('#menu-heading .q-tag')->text());

        $this->move('C', 'Down');
        self::assertSame(['A', 'B', 'C'], $this->names($this->editor()));
        self::assertCount(0, $this->editor()->filter('#menu-heading .q-tag--warn'), 'Up and back: nothing changed.');

        $this->move('B', 'Under the row above');
        self::assertNotice('success', 'B: position 1 of 1, under A. Not published yet.');
        $page = $this->editor();
        self::assertSame(['B'], $page->filter('.menu-tree__level .menu-row__name')->each(static fn (Crawler $name): string => $name->text()));
        self::assertSame(['Out a level'], $this->moves($page, 'B'), 'Alone under A, and as deep as the header goes.');

        $this->move('B', 'Out a level');
        self::assertNotice('success', 'B: position 2 of 3, top level. Not published yet.');
        self::assertSame(['Down'], $this->moves($this->editor(), 'A'));
    }

    public function testAMoveThatCantBeIsSaidAndChangesNothing(): void
    {
        $this->signIn('admin');
        $this->publishLinks(['A', 'B']);
        $page = $this->editor();
        $id = $this->rowId($page, 'A');

        $this->client->request('POST', '/admin/navigation/header', ['_token' => $this->token($page), 'version' => $this->version(), 'do' => 'move', 'id' => $id, 'direction' => 'up']);
        $page = $this->client->followRedirect();

        self::assertNotice('error', 'A can’t move up: it’s the first.');
        self::assertNull($this->service(Menus::class)->find('header')?->draft, 'Nothing saved.');

        $this->client->request('POST', '/admin/navigation/footer', ['_token' => $this->token($page), 'version' => 0, 'do' => 'move', 'id' => 'nope', 'direction' => 'sideways']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testLinksAndNamesAreCheckedAndTheErrorsLinkToTheirFields(): void
    {
        $this->signIn('admin');
        $this->publishLinks(['Shop']);

        foreach ([
            'a script' => [['url' => 'javascript:alert(1)', 'title' => 'X'], 'url', 'A link starts with "https://"'],
            'another site that looks like a path' => [['url' => '//evil.example', 'title' => 'X'], 'url', 'goes to another site'],
            'no link' => [['url' => '', 'title' => 'X'], 'url', 'Enter the link it goes to.'],
            'a link without a name' => [['url' => '/x', 'title' => ''], 'title', 'A link needs a name'],
            'a name the menu has at that level' => [['url' => '/x', 'title' => 'shop'], 'title', 'is in the menu at this level already'],
        ] as $case => [$values, $field, $message]) {
            $page = $this->client->request('GET', '/admin/navigation/header?item=new&goes=url');
            $page = $this->client->submit($page->filter('#menu-form')->selectButton('Add')->form($values));

            self::assertResponseStatusCodeSame(422, $case);
            self::assertStringContainsString($message, $page->filter('.q-error-summary')->text(), $case);
            self::assertSame('#menu-'.$field, $page->filter('.q-error-summary a')->attr('href'), $case);
            self::assertSame($values['url'], $page->filter('#menu-url')->attr('value'), 'What was typed stays: '.$case);
        }

        self::assertNull($this->service(Menus::class)->find('header')?->draft, 'Nothing saved.');
    }

    public function testAnEntryWhosePageVisitorsCantSeeIsFlagged(): void
    {
        $this->signIn('admin');
        $about = $this->content('page', 'About')->published()->create();
        $team = $this->content('page', 'Team')->published()->create();
        $plans = $this->content('page', 'Plans')->create();
        $old = $this->content('page', 'Old')->published()->create();
        $this->publish('header', [
            ['target' => ['content' => $about->id], 'children' => [['target' => ['content' => $team->id]], ['target' => ['url' => '/visit'], 'title' => 'Visit']]],
            ['target' => ['content' => $plans->id]],
            ['target' => ['content' => $old->id]],
        ]);
        $this->service(ContentWriter::class)->transition($about->id, $about->version, Status::UNPUBLISH);
        $this->service(ContentWriter::class)->trash($old->id, $old->version);

        $flags = $this->editor()->filter('.menu-row__flag')->each(static fn (Crawler $flag): string => preg_replace('/\s+/', ' ', trim($flag->text())) ?? '');

        self::assertSame([
            '“About” isn’t published: it’s hidden from the menu until it is. The 2 entries under it show in its place.',
            '“Plans” isn’t published: it’s hidden from the menu until it is.',
            '“Old” is in the trash: it’s hidden from the menu until it’s restored.',
        ], $flags);

        $this->service(ContentWriter::class)->purge($old->id);
        self::assertStringContainsString('“Old” was deleted: it’s hidden from the menu.', $this->editor()->filter('.menu-tree')->text(), 'Named by the title it had when it was chosen.');
    }

    public function testEditingKeepsTheEntryAndRemovingTheLastLeavesAnEmptyMenuThatAsksBeforeItsPublished(): void
    {
        $this->signIn('admin');
        $this->publishLinks(['Shop']);
        $page = $this->editor();

        $page = $this->client->click($page->selectLink('Edit Shop')->link());
        self::assertSame('Change “Shop”', $page->filter('#menu-form h3')->text());
        $this->client->submit($page->filter('#menu-form')->selectButton('Save')->form(['title' => 'Store']));
        $page = $this->client->followRedirect();
        self::assertSame(['Store'], $this->names($page));
        self::assertSame('draft: 1 change', $page->filter('#menu-heading .q-tag')->text(), 'A rename is one change.');

        $this->client->submit($page->selectButton('Remove Store')->form());
        $page = $this->client->followRedirect();
        self::assertNotice('success', 'Store is removed. Not published yet.');
        self::assertSame('This menu is empty. Add a page or a link.', $page->filter('.menu-editor__empty')->text());
        self::assertSame('', $page->filter('#menu-add')->attr('autofocus'), 'Focus on adding one.');

        $this->client->submit($page->selectButton('Publish the menu')->form());
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextSame('h1', 'Publish an empty Header?');
        self::assertCount(1, $this->audited('navigation.published'), 'Asked first.');

        $this->client->submit($this->client->getCrawler()->selectButton('Publish the empty menu')->form());
        $this->client->followRedirect();
        self::assertSame([], $this->service(Menus::class)->find('header')?->published?->items);
        self::assertSame([], $this->siteHeader(), 'Published empty stays empty.');

        $this->client->submit($this->editor()->selectButton('Publish the menu')->form());
        $this->client->followRedirect();
        self::assertNotice('success', 'Nothing to publish: visitors see this menu already.');
    }

    public function testTheDraftIsSharedUndoneByWhoMadeTheChangeAndAStaleFormSavesNothing(): void
    {
        $this->signIn('admin');
        $this->publishLinks(['A', 'B']);
        $stale = $this->editor();

        $this->move('B', 'Up');
        $this->client->submit($stale->selectButton('Remove A')->form());
        $this->client->followRedirect();
        self::assertNotice('error', 'Someone changed this menu’s draft since you opened it. Nothing was saved');
        self::assertSame(['B', 'A'], $this->names($this->editor()));

        $grace = $this->createUser('Grace', [Role::ADMIN]);
        $this->service(Menus::class)->saveDraft('header', MenuTree::fromArray([['target' => ['url' => '/c'], 'title' => 'C']]), $this->version(), $grace->id);
        $this->client->submit($this->editor()->selectButton('Undo my last change')->form());
        $this->client->followRedirect();
        self::assertNotice('error', 'Someone changed this menu after you, so your last change can’t be undone here.');

        $this->service(Menus::class)->undo('header', $grace->id);
        $this->client->submit($this->editor()->selectButton('Undo my last change')->form());
        $this->client->followRedirect();
        self::assertNotice('success', 'Your last change is undone. Not published yet.');
        self::assertSame(['A', 'B'], $this->names($this->editor()), 'Their own move, undone.');
    }

    public function testAPublishFromAPageOpenedBeforeSomeoneElsesChangePublishesNothing(): void
    {
        $this->signIn('admin');
        $this->publishLinks(['A', 'B']);
        $this->move('B', 'Up');
        $stale = $this->editor();

        $grace = $this->createUser('Grace', [Role::ADMIN]);
        $this->service(Menus::class)->saveDraft('header', MenuTree::fromArray([['target' => ['url' => '/c'], 'title' => 'C']]), $this->version(), $grace->id);
        $this->client->submit($stale->selectButton('Publish the menu')->form());
        $this->client->followRedirect();
        self::assertNotice('error', 'Someone changed this menu’s draft since you opened it. Nothing was saved');
        self::assertSame(['A', 'B'], $this->siteHeader(), 'Their unseen draft stays a draft.');

        // The same for the question an empty menu asks first
        $this->service(Menus::class)->saveDraft('header', MenuTree::fromArray([]), $this->version(), $grace->id);
        $question = $this->client->submit($this->editor()->selectButton('Publish the menu')->form());
        self::assertResponseStatusCodeSame(422);
        $this->service(Menus::class)->saveDraft('header', MenuTree::fromArray([['target' => ['url' => '/d'], 'title' => 'D']]), $this->version(), $grace->id);
        $this->client->submit($question->selectButton('Publish the empty menu')->form());
        $this->client->followRedirect();
        self::assertNotice('error', 'Nothing was saved');
        self::assertSame(['A', 'B'], $this->siteHeader());
    }

    public function testThePreviewShowsTheDraftOnlyToWhoAskedAndAPublishIsUndoneOnlyByWhoMadeIt(): void
    {
        $this->signIn('admin');
        $this->publishLinks(['A']);
        $this->client->submit($this->editor()->selectButton('Remove A')->form());

        $this->client->submit($this->editor()->selectButton('Preview on the site')->form());
        self::assertResponseRedirects('/');
        self::assertSame([], $this->siteHeader(), 'The draft, to who previews it.');
        $this->signOut();
        self::assertSame(['A'], $this->siteHeader(), 'Everyone else sees what\'s published.');

        $this->signIn('admin');
        $this->publishLinks(['B']);
        $this->client->request('POST', '/admin/navigation-undo', ['_token' => $this->token($this->editor()), 'entry' => $this->assertAudited('navigation.published', 'header')->id]);
        self::assertResponseStatusCodeSame(403, 'Published by someone else (here, the console).');
    }

    public function testTheEditorsQueriesDontGrowWithTheMenu(): void
    {
        $this->signIn('admin');
        $pages = fn (int $from, int $to): array => array_map(fn (int $n): array => ['target' => ['content' => $this->content('page', 'Page '.$n)->published()->create()->id], 'children' => [['target' => ['url' => '/'.$n], 'title' => 'Link '.$n]]], range($from, $to));
        $queries = function (string $url): int {
            $log = $this->service(QueryLog::class);
            $log->start();
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();

            return \count($log->stop());
        };

        $this->publish('header', $pages(1, 2));
        $few = $queries('/admin/navigation/header?item=new');
        self::assertLessThanOrEqual(15, $few, 'A budget for the editor, with its form open.');

        $this->publish('header', $pages(3, 22));
        self::assertLessThanOrEqual($few, $queries('/admin/navigation/header?item=new'), 'As many queries for ten times the entries.');
    }

    public function testWhilePreviewingTheEditorStillComparesWithWhatVisitorsSee(): void
    {
        $this->signIn('admin');
        $this->content('page', 'About')->published()->create();
        $this->client->submit($this->editor()->selectButton('Remove About')->form());
        $this->client->submit($this->editor()->selectButton('Preview on the site')->form());
        self::assertSame([], $this->siteHeader(), 'The draft, on the site.');

        $page = $this->editor();
        self::assertSame('draft: 1 change', $page->filter('#menu-heading .q-tag')->text(), 'Never published: compared with the top-level pages, not the draft.');
        self::assertStringContainsString('Until this menu is first published', $page->filter('.menu-editor__tree')->text());
    }

    public function testSeveralMovesAtOnceAreOneChangeAndRefusedWhole(): void
    {
        $this->signIn('admin');
        $this->publishLinks(['A', 'B', 'C']);
        $send = function (string $directions): void {
            $page = $this->editor();
            $this->client->request('POST', '/admin/navigation/header', ['_token' => $this->token($page), 'version' => $this->version(), 'do' => 'move', 'id' => $this->rowId($page, 'C'), 'direction' => $directions]);
        };

        $send('up,up');
        $this->client->followRedirect();
        self::assertNotice('success', 'C: position 1 of 3, top level. Not published yet.');
        self::assertSame(['C', 'A', 'B'], $this->names($this->editor()));
        $this->client->submit($this->editor()->selectButton('Undo my last change')->form());
        self::assertSame(['A', 'B', 'C'], $this->names($this->editor()), 'One undo takes back the whole drag.');

        $send('up,up,up');
        $this->client->followRedirect();
        self::assertNotice('error', 'C can’t move up: it’s the first.');
        self::assertSame(['A', 'B', 'C'], $this->names($this->editor()), 'Nothing of it is saved.');

        $send('up,sideways');
        self::assertResponseStatusCodeSame(404);
        $send(implode(',', array_fill(0, 101, 'up')));
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['A', 'B', 'C'], $this->names($this->editor()));
    }

    public function testEachRowSaysTheMovesItCantMakeAsTheFormWould(): void
    {
        $this->signIn('admin');
        $this->publish('header', [['target' => ['url' => '/a'], 'title' => 'A', 'children' => [['target' => ['url' => '/b'], 'title' => 'B']]]]);
        $page = $this->editor();
        $refused = function (string $name) use ($page): array {
            $refused = json_decode((string) $page->filter('#entry-'.$this->rowId($page, $name))->attr('data-refused'), true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($refused);

            return $refused;
        };

        self::assertSame([
            'up' => 'A can’t move up: it’s the first.',
            'down' => 'A can’t move down: it’s the last.',
            'in' => 'A can’t go under the entry above: there’s none.',
            'out' => 'A can’t move out a level: it’s at the top level.',
        ], $refused('A'));
        self::assertSame([
            'up' => 'B can’t move up: it’s the first.',
            'down' => 'B can’t move down: it’s the last.',
            'in' => 'B can’t go under the entry above: there’s none.',
        ], $refused('B'), 'Out a level it can.');
        self::assertCount(0, $page->filter('form[data-undo]'), 'Nothing to undo yet.');

        $this->move('B', 'Out a level');
        self::assertCount(1, $this->editor()->filter('form[data-undo] button[aria-keyshortcuts="Control+Z"]'), 'Ctrl+Z presses Undo.');
    }

    public function testAPageChosenShowsItsTitleAsTheNameUntilOneIsWritten(): void
    {
        $this->signIn('admin');
        $about = $this->content('page', 'About us')->published()->create();
        $this->client->request('GET', '/admin/navigation/header?item=new');
        self::assertSelectorNotExists('#menu-title[placeholder]', 'Nothing chosen yet.');
        self::assertSame('About us', $this->client->getCrawler()->filter('#menu-content option[value="'.$about->id.'"]')->attr('data-title'));

        $page = $this->client->request('GET', '/admin/navigation/header');
        $this->client->submit($page->selectButton('Remove About us')->form());
        $this->client->request('GET', '/admin/navigation/header?item=new');
        $this->client->submit($this->client->getCrawler()->selectButton('Add')->form(['goes' => 'content', 'content' => $about->id, 'title' => '']));
        $this->client->request('GET', '/admin/navigation/header?item='.$this->rowId($this->editor(), 'About us'));
        self::assertSame('About us', $this->client->getCrawler()->filter('#menu-title')->attr('placeholder'), 'Its own page, when it has no name of its own.');
        self::assertSame('', $this->client->getCrawler()->filter('#menu-title')->attr('value'));

        $this->client->request('GET', '/admin/content-search?types=page&q=about', server: ['HTTP_ACCEPT' => 'application/json']);
        $found = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($found);
        self::assertIsArray($found[0] ?? null);
        self::assertSame('About us', $found[0]['title'] ?? null, 'A page found by typing has its title too.');
    }

    public function testOnlyWhoMayChangeTheMenusSeesOrChangesThem(): void
    {
        $this->publishLinks(['A']);
        $this->signIn('admin');
        $token = $this->token($this->editor());

        $this->signIn('editor');
        $this->client->request('GET', '/admin/navigation');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/navigation/header', ['_token' => $token, 'do' => 'remove', 'id' => 'x']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/');
        self::assertSelectorNotExists('a[href="/admin/navigation"]', 'Not in the menu.');

        $this->service(Permissions::class)->grant(Role::EDITOR, ['quire.navigation.manage']);
        $this->client->request('GET', '/admin/navigation');
        self::assertResponseIsSuccessful();
    }

    public function testTheLookPageSaysWhichMenusAThemeDoesntShow(): void
    {
        $this->signIn('admin');
        $this->publishLinks(['A'], 'footer');

        $page = $this->client->request('GET', '/admin/themes');
        $orphan = $page->filter('.look')->reduce(static fn (Crawler $card): bool => str_contains($card->text(), 'Orphan'));

        self::assertStringContainsString('Footer isn’t shown by', $orphan->text());
        self::assertStringContainsString('kept, and shown again with a theme that has that menu.', $orphan->text());
        self::assertStringNotContainsString('isn’t shown', $page->filter('.look--active')->text());
    }

    /**
     * @param list<string> $titles
     */
    private function publishLinks(array $titles, string $menu = 'header'): void
    {
        $this->publish($menu, array_map(static fn (string $title): array => ['target' => ['url' => '/'.strtolower($title)], 'title' => $title], $titles));
    }

    /**
     * @param list<array<string, mixed>> $tree
     */
    private function publish(string $menu, array $tree): void
    {
        // As the console does: by nobody signed in
        $this->service(Menus::class)->publish($menu, MenuTree::fromArray($tree), null);
    }

    private function editor(string $menu = 'header'): Crawler
    {
        return $this->client->request('GET', '/admin/navigation/'.$menu);
    }

    private function move(string $name, string $label): void
    {
        $page = $this->editor();
        $row = $page->filter('.menu-row')->reduce(static fn (Crawler $row): bool => $name === $row->filter('.menu-row__name')->text());
        $this->client->submit($row->filter('.menu-row__moves button')->reduce(static fn (Crawler $button): bool => $label === $button->text())->form());
        $this->client->followRedirect();
    }

    /**
     * @return list<string> The moves a row offers
     */
    private function moves(Crawler $page, string $name): array
    {
        return $page->filter('.menu-row')->reduce(static fn (Crawler $row): bool => $name === $row->filter('.menu-row__name')->text())->filter('.menu-row__moves button')->each(static fn (Crawler $button): string => $button->text());
    }

    private function rowId(Crawler $page, string $name): string
    {
        return substr((string) $page->filter('.menu-row')->reduce(static fn (Crawler $row): bool => $name === $row->filter('.menu-row__name')->text())->attr('id'), \strlen('entry-'));
    }

    private function token(Crawler $page): string
    {
        return (string) $page->filter('form[action$="/navigation/header"] input[name=_token]')->first()->attr('value');
    }

    private function version(): int
    {
        return $this->service(Menus::class)->find('header')->version ?? 0;
    }

    /**
     * @return list<string> Every entry's name, in order, those under another after it
     */
    private function names(Crawler $page): array
    {
        return $page->filter('.menu-row__name')->each(static fn (Crawler $name): string => $name->text());
    }

    /**
     * @return list<string> What the site's header shows, every level
     */
    private function siteHeader(): array
    {
        $page = $this->client->request('GET', '/');

        return $page->filter('.qd-site-nav a, .qd-site-nav button')->each(static fn (Crawler $link): string => trim($link->text()));
    }
}
