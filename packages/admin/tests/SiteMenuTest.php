<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Quire\Admin\Content\ContentLists;
use Quire\Admin\Navigation\AdminMenu;
use Quire\Admin\Navigation\MenuItem;
use Quire\Permission\Permissions;
use Quire\Permission\StrictGrants;
use Quire\Testing\AdminTestCase;
use Quire\Translation\Labels;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The Site section: one list of its pages, from what's declared, the same beside each of them.
 *
 * @phpstan-import-type Entry from AdminMenu
 */
final class SiteMenuTest extends AdminTestCase
{
    private const array PAGES = ['/admin/settings', '/admin/settings/content', '/admin/themes', '/admin/schema', '/admin/schema/types/new', '/admin/extensions', '/admin/extensions/quire-admin/disable', '/admin/setup'];

    public function testEveryPageOfTheSiteHasTheSameList(): void
    {
        $this->signIn('admin');
        $lists = [];
        $current = [];

        foreach (self::PAGES as $page) {
            $crawler = $this->client->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            $lists[$page] = $crawler->filter('nav.q-site__nav a')->each(static fn (Crawler $a): string => $a->text().' '.$a->attr('href'));
            $current[$page] = $crawler->filter('nav.q-site__nav [aria-current=page]')->each(static fn (Crawler $a): string => $a->text());
            self::assertCount(0, $crawler->filter('.q-tabs, .section-switch'), $page.' has no other way around.');
            self::assertSame('Site', $crawler->filter('nav.q-site__nav')->attr('aria-label'));
            self::assertCount(1, $crawler->filter('h1'), $page);
        }

        self::assertSame(['Overview /admin/settings', 'General /admin/settings#general', 'Look /admin/themes', 'Navigation menu /admin/navigation', 'Content types /admin/schema', 'Extensions /admin/extensions', 'Server setup /admin/setup'], $lists['/admin/settings']);
        self::assertCount(1, array_unique($lists, \SORT_REGULAR), 'On every page.');
        self::assertSame([['Overview'], ['Overview'], ['Look'], ['Content types'], ['Content types'], ['Extensions'], ['Extensions'], ['Server setup']], array_values($current));
        $crawler = $this->client->request('GET', '/admin/setup');
        self::assertSame(['For whoever runs the site'], $crawler->filter('.q-site__group')->each(static fn (Crawler $p): string => $p->text()), 'A group without entries has no heading.');
        self::assertCount(0, $this->client->request('GET', '/admin/users')->filter('.q-site__nav'), 'Only in this section.');
    }

    public function testAnEditorHasNoSiteSection(): void
    {
        $this->signIn('editor');

        self::assertCount(0, $this->client->request('GET', '/admin')->filter('.q-rail a[href="/admin/settings"]'));
        $refused = $this->client->request('GET', '/admin/settings');
        self::assertResponseStatusCodeSame(403);
        self::assertCount(0, $refused->filter('.q-site__nav'));
    }

    public function testExtensionsPagesAreInTheirGroupInOrder(): void
    {
        $this->signInTo('admin');
        $menu = $this->menu([
            $this->entry('b.second', 'quire_admin_themes', order: 5, group: 'features'),
            $this->entry('z.own', 'quire_admin_settings'),
            $this->entry('a.first', 'quire_admin_extensions', order: 5, group: 'features'),
            $this->entry('o.last', 'quire_admin_setup', order: 1, group: 'operator'),
            $this->entry('elsewhere', 'quire_admin_users', section: 'users'),
        ]);

        self::assertSame(['' => ['z.own'], 'features' => ['a.first', 'b.second'], 'operator' => ['o.last']], $this->ids($menu->site()));
    }

    public function testWhatTakesAProtectedPermissionIsLockedForThoseWhoManagePermissions(): void
    {
        $this->signInTo('admin');
        $open = $this->entry('open', 'quire_admin_settings', ability: 'quire.settings.manage');
        $strict = $this->entry('strict', 'quire_admin_themes', ability: StrictGrants::ABILITY, group: 'features');
        $menu = $this->menu([$open, $strict]);

        self::assertSame(['' => ['open'], 'features' => ['strict']], $this->ids($menu->site()));
        self::assertFalse($menu->site()[''][0]->locked);
        self::assertTrue($menu->site()['features'][0]->locked);
        self::assertSame(['site' => ['open']], $this->ids(array_intersect_key($menu->sections(), ['site' => true])), 'The rail and what Ctrl K finds have only what opens.');
        self::assertSame([], $this->menu([$strict])->site(), 'Nothing there opens: no list, and no section.');

        $this->service(Permissions::class)->grant('editor', ['quire.settings.manage']);
        $this->signInTo('editor');
        self::assertSame(['' => ['open']], $this->ids($this->menu([$open, $strict])->site()), 'Someone who can do nothing about it doesn\'t hear of it.');
    }

    public function testAnOrdinaryPermissionIsNeverShownAsLocked(): void
    {
        $this->service(Permissions::class)->grant('editor', ['quire.permissions.manage']);
        $this->signInTo('editor');
        $menu = $this->menu([$this->entry('open', 'quire_admin_settings'), $this->entry('ordinary', 'quire_admin_themes', ability: 'quire.themes.manage')]);

        self::assertSame(['' => ['open']], $this->ids($menu->site()));
    }

    /**
     * Signs in and opens a page, so that the menu built here is this person's.
     */
    private function signInTo(string $role): void
    {
        $this->signIn($role);
        $this->client->disableReboot();
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
    }

    /**
     * @param list<Entry> $entries
     */
    private function menu(array $entries): AdminMenu
    {
        return new AdminMenu($entries, $this->service(Security::class), $this->service(UrlGeneratorInterface::class), $this->service(RequestStack::class), $this->service(TranslatorInterface::class), $this->service(ContentLists::class), $this->service(Labels::class), $this->service(Permissions::class));
    }

    /**
     * @return Entry
     */
    private function entry(string $id, string $route, ?string $ability = null, string $section = 'site', int $order = 100, ?string $group = null): array
    {
        return ['id' => $id, 'label' => $id, 'route' => $route, 'parameters' => [], 'ability' => $ability, 'section' => $section, 'order' => $order, 'group' => $group, 'owner' => 'quire-admin'];
    }

    /**
     * @param array<string, list<MenuItem>> $menu
     *
     * @return array<string, list<string>>
     */
    private function ids(array $menu): array
    {
        return array_map(static fn (array $items): array => array_map(static fn (MenuItem $item): string => $item->id, $items), $menu);
    }
}
