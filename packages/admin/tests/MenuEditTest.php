<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\Admin\Site\Menu\MenuChanges;
use Quire\Admin\Site\Menu\MenuEdit;
use Quire\Admin\Site\Menu\MenuEditRefusedException;
use Quire\Theme\Navigation\Menu\MenuItem;
use Quire\Theme\Navigation\Menu\MenuTree;

/**
 * The editor's changes to a menu, each one entry's, and how many a draft makes (up and
 * back counts nothing, a parent removed counts one, a rename one).
 */
final class MenuEditTest extends TestCase
{
    /**
     * Home, About (Team, Visit), Blog.
     */
    private function menu(): MenuTree
    {
        return new MenuTree([
            $this->entry('home'),
            $this->entry('about', [$this->entry('team'), $this->entry('visit')]),
            $this->entry('blog'),
        ]);
    }

    /**
     * @param list<MenuItem> $children
     */
    private function entry(string $id, array $children = []): MenuItem
    {
        return new MenuItem($id, MenuItem::URL, '/'.$id, ucfirst($id), children: $children);
    }

    /**
     * @return list<string|array<string, mixed>> The IDs, an entry with those under it as [id => [...]]
     */
    private static function shape(MenuTree|MenuItem $tree): array
    {
        $items = $tree instanceof MenuTree ? $tree->items : $tree->children;

        return array_map(static fn (MenuItem $item): string|array => [] === $item->children ? $item->id : [$item->id => self::shape($item)], $items);
    }

    /**
     * @return iterable<string, array{0: string, 1: MenuEdit::UP|MenuEdit::DOWN|MenuEdit::IN|MenuEdit::OUT, 2: list<mixed>, 3?: int}>
     */
    public static function moves(): iterable
    {
        yield 'up' => ['blog', MenuEdit::UP, ['home', 'blog', ['about' => ['team', 'visit']]]];
        yield 'down' => ['home', MenuEdit::DOWN, [['about' => ['team', 'visit']], 'home', 'blog']];
        yield 'up among those under another' => ['visit', MenuEdit::UP, ['home', ['about' => ['visit', 'team']], 'blog']];
        yield 'under the entry above, as its last' => ['blog', MenuEdit::IN, ['home', ['about' => ['team', 'visit', 'blog']]]];
        yield 'out a level, right after its parent' => ['team', MenuEdit::OUT, ['home', ['about' => ['visit']], 'team', 'blog']];
        yield 'under the entry above, with those under it' => ['about', MenuEdit::IN, [['home' => [['about' => ['team', 'visit']]]], 'blog'], 3];
    }

    /**
     * @param MenuEdit::UP|MenuEdit::DOWN|MenuEdit::IN|MenuEdit::OUT $direction
     * @param list<mixed>                                            $shape
     */
    #[DataProvider('moves')]
    public function testMoves(string $id, string $direction, array $shape, int $depth = 2): void
    {
        $moved = MenuEdit::move($this->menu(), $id, $direction, $depth);

        self::assertSame($shape, self::shape($moved));
        self::assertSame($this->menu()->count(), $moved->count(), 'Nothing lost or doubled.');
    }

    /**
     * @return iterable<string, array{string, MenuEdit::UP|MenuEdit::DOWN|MenuEdit::IN|MenuEdit::OUT, string}>
     */
    public static function refusedMoves(): iterable
    {
        yield 'the first up' => ['home', MenuEdit::UP, MenuEditRefusedException::FIRST];
        yield 'the first among those under another up' => ['team', MenuEdit::UP, MenuEditRefusedException::FIRST];
        yield 'the last down' => ['blog', MenuEdit::DOWN, MenuEditRefusedException::LAST];
        yield 'the first under nothing' => ['home', MenuEdit::IN, MenuEditRefusedException::FIRST_UNDER];
        yield 'deeper than the theme draws' => ['visit', MenuEdit::IN, MenuEditRefusedException::TOO_DEEP];
        yield 'an entry with those under it, too deep with them' => ['about', MenuEdit::IN, MenuEditRefusedException::TOO_DEEP];
        yield 'out of the top level' => ['blog', MenuEdit::OUT, MenuEditRefusedException::TOP];
        yield 'one that isn\'t there' => ['shop', MenuEdit::UP, MenuEditRefusedException::GONE];
    }

    /**
     * @param MenuEdit::UP|MenuEdit::DOWN|MenuEdit::IN|MenuEdit::OUT $direction
     */
    #[DataProvider('refusedMoves')]
    public function testMovesThatCantBe(string $id, string $direction, string $reason): void
    {
        try {
            MenuEdit::move($this->menu(), $id, $direction, 2);
            self::fail('Moved.');
        } catch (MenuEditRefusedException $e) {
            self::assertSame($reason, $e->reason);
            self::assertSame($id, $e->id);
        }
    }

    public function testAddsChangesAndRemovesOneEntry(): void
    {
        $menu = MenuEdit::add($this->menu(), $this->entry('shop'), null, 2);
        self::assertSame(['home', ['about' => ['team', 'visit']], 'blog', 'shop'], self::shape($menu));

        $menu = MenuEdit::add($menu, $this->entry('ohrid'), 'about', 2);
        self::assertSame(['home', ['about' => ['team', 'visit', 'ohrid']], 'blog', 'shop'], self::shape($menu));

        $menu = MenuEdit::change($menu, 'ohrid', MenuItem::URL, '/ohrid', 'Visiting us in Ohrid');
        self::assertSame('Visiting us in Ohrid', MenuEdit::locate($menu, 'ohrid')['item']->title ?? null);
        $at = MenuEdit::locate($menu, 'ohrid');
        self::assertNotNull($at);
        self::assertSame([3, 3, 2, 'about'], [$at['position'], $at['of'], $at['level'], $at['parent']?->id]);

        $menu = MenuEdit::remove($menu, 'about');
        self::assertSame(['home', 'blog', 'shop'], self::shape($menu), 'With those under it.');

        $this->expectExceptionObject(new MenuEditRefusedException(MenuEditRefusedException::TOO_DEEP, 'team'));
        MenuEdit::add($this->menu(), $this->entry('deep'), 'team', 2);
    }

    public function testAChangedTargetIsNotedAgain(): void
    {
        $menu = new MenuTree([new MenuItem('a', MenuItem::CONTENT, '0f8e2b7c-5d1a-4c3e-9b6f-2a4d8c1e7f90', null, 'About')]);

        self::assertSame('About', MenuEdit::change($menu, 'a', MenuItem::CONTENT, '0f8e2b7c-5d1a-4c3e-9b6f-2a4d8c1e7f90', 'Us')->items[0]->seenTitle, 'Renamed only.');
        self::assertNull(MenuEdit::change($menu, 'a', MenuItem::URL, '/us', 'Us')->items[0]->seenTitle);
    }

    public function testCountsChangesAsPeopleMakeThem(): void
    {
        $published = $this->menu();
        $count = static fn (MenuTree $draft): int => MenuChanges::count($published, $draft);

        self::assertSame(0, $count($published));
        self::assertSame(0, $count(MenuEdit::move(MenuEdit::move($published, 'blog', MenuEdit::UP, 2), 'blog', MenuEdit::DOWN, 2)), 'Up and back.');
        self::assertSame(0, $count(MenuEdit::move(MenuEdit::move($published, 'visit', MenuEdit::OUT, 2), 'visit', MenuEdit::IN, 2)), 'Out and back under it.');
        self::assertSame(1, $count(MenuEdit::move($published, 'blog', MenuEdit::UP, 2)));
        self::assertSame(1, $count(MenuEdit::remove($published, 'about')), 'A parent removed, with those under it.');
        self::assertSame(1, $count(MenuEdit::change($published, 'home', MenuItem::URL, '/home', 'Start')), 'A rename.');
        self::assertSame(1, $count(MenuEdit::add($published, $this->entry('shop'), null, 2)));
        self::assertSame(1, $count(MenuEdit::move($published, 'team', MenuEdit::OUT, 2)), 'Moved out a level: the lists it left and joined keep their order.');
        self::assertSame(2, $count(MenuEdit::move(MenuEdit::move($published, 'blog', MenuEdit::UP, 2), 'visit', MenuEdit::UP, 2)), 'Two lists in another order.');
        self::assertSame(\count($published->all()), MenuChanges::count(new MenuTree(), $published), 'Every entry of a first menu is an addition.');
    }
}
