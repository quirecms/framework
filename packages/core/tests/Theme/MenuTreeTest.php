<?php

declare(strict_types=1);

namespace Quire\Tests\Theme;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\Theme\Navigation\Menu\InvalidMenuException;
use Quire\Theme\Navigation\Menu\MenuItem;
use Quire\Theme\Navigation\Menu\MenuTree;

/**
 * A stored menu is always one a theme can draw and a visitor can follow without being taken to another
 * site unawares: its links, its depth, its size and its names are checked whenever one is read.
 */
final class MenuTreeTest extends TestCase
{
    private const string ITEM = '0f8e2b7c-5d1a-4c3e-9b6f-2a4d8c1e7f90';

    public function testReadsTheStoredFormAndAPlainList(): void
    {
        $tree = MenuTree::fromArray([
            ['id' => 'about', 'target' => ['content' => self::ITEM], 'children' => [
                ['target' => ['url' => '/visit'], 'title' => ' Visiting us in Ohrid '],
            ]],
            ['target' => ['list' => 'post'], 'title' => 'Blog'],
            ['target' => ['url' => 'https://example.org/map'], 'title' => 'Map'],
        ]);

        self::assertSame(4, $tree->count());
        self::assertSame(['about', MenuItem::CONTENT, self::ITEM, null], [$tree->items[0]->id, $tree->items[0]->kind, $tree->items[0]->target, $tree->items[0]->title], 'An item follows its title unless the menu gives one.');
        self::assertSame('Visiting us in Ohrid', $tree->items[0]->children[0]->title);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $tree->items[1]->id, 'An entry without an ID gets one.');

        $stored = $tree->toArray();
        self::assertSame(MenuTree::VERSION, $stored['v']);
        self::assertTrue(MenuTree::fromArray($stored)->equals($tree), 'What it stores reads back the same.');
        self::assertTrue(MenuTree::fromJson($tree->toJson())->equals($tree));
    }

    public function testReadsTheFirstStoredFormWithItsKeysInAnyOrder(): void
    {
        // As PostgreSQL gives JSONB back: keys by length, then alphabetically.
        $tree = MenuTree::fromJson('{"v": 1, "items": [{"id": "a", "title": "Visit", "target": {"url": "/visit"}, "children": [], "seen_title": "Visiting"}]}');

        self::assertSame(['Visit', 'Visiting'], [$tree->items[0]->title, $tree->items[0]->seenTitle]);
        self::assertSame('/visit', $tree->items[0]->target);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function linksThatStay(): iterable
    {
        yield 'a path' => ['/visit'];
        yield 'the homepage' => ['/'];
        yield 'a path with a query' => ['/search?q=ohrid#results'];
        yield 'https' => ['https://example.org/map'];
        yield 'http' => ['http://example.org'];
        yield 'email' => ['mailto:hello@example.org'];
        yield 'phone' => ['tel:+38970123456'];
    }

    #[DataProvider('linksThatStay')]
    public function testLinksThatMayBeStored(string $url): void
    {
        self::assertNull(MenuTree::linkProblem($url));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function linksThatLeaveUnawares(): iterable
    {
        yield 'a protocol-relative path' => ['//evil.example', 'starts with one slash'];
        yield 'a backslash after the slash' => ['/\evil.example', 'no backslashes'];
        yield 'a backslash further on' => ['/visit\..\evil', 'no backslashes'];
        yield 'a script' => ['javascript:alert(1)', 'starts with "https://"'];
        yield 'data' => ['data:text/html,<p>', 'starts with "https://"'];
        yield 'a relative path' => ['visit', 'starts with "https://"'];
        yield 'a tab inside' => ["/vi\tsit", 'no spaces or invisible characters'];
        yield 'a newline inside' => ["https://example.org/\nevil", 'no spaces or invisible characters'];
        yield 'a space before' => [' /visit', 'no spaces or invisible characters'];
        yield 'a space after' => ['/visit ', 'no spaces or invisible characters'];
        yield 'a space inside' => ['/visit us', 'no spaces or invisible characters'];
        yield 'a zero-width space' => ["/vis\u{200B}it", 'no spaces or invisible characters'];
        yield 'a user before the host' => ['https://example.org@evil.example/', 'starts with "https://"'];
        yield 'empty' => ['', 'can\'t be empty'];
    }

    #[DataProvider('linksThatLeaveUnawares')]
    public function testLinksThatAreRefused(string $url, string $why): void
    {
        self::assertStringContainsString($why, (string) MenuTree::linkProblem($url));

        $this->expectException(InvalidMenuException::class);
        $this->expectExceptionMessageIsOrContains('The menu, entry 1: ');
        MenuTree::fromArray([['target' => ['url' => $url], 'title' => 'Away']]);
    }

    /**
     * @return iterable<string, array{mixed, string, 2?: int}>
     */
    public static function menusThatCantBeStored(): iterable
    {
        $link = static fn (string $title, array $children = []): array => ['target' => ['url' => '/'.strtolower(str_replace(' ', '-', $title))], 'title' => $title, 'children' => $children];

        yield 'another version' => [['v' => 2, 'items' => []], 'A menu is {"v": 1'];
        yield 'not a list' => ['header', 'A menu\'s entries are a list.'];
        yield 'two targets' => [[['target' => ['url' => '/a', 'list' => 'post'], 'title' => 'A']], '"target" is one of'];
        yield 'an unknown key' => [[['target' => ['url' => '/a'], 'title' => 'A', 'icon' => 'x']], '"icon" is not a known key'];
        yield 'an item not by ID' => [[['target' => ['content' => 'about']]], 'An item is given by its ID.'];
        yield 'a link without a title' => [[['target' => ['url' => '/a']]], 'a link needs a "title"'];
        yield 'a title on two lines' => [[['target' => ['url' => '/a'], 'title' => "A\nB"]], '"title" is text of up to 200 characters, on one line.'];
        yield 'the same ID twice' => [[['id' => 'x', 'target' => ['url' => '/a'], 'title' => 'A'], ['id' => 'x', 'target' => ['url' => '/b'], 'title' => 'B']], 'its "id" must be unique'];
        yield 'the same name side by side' => [[$link('About'), $link('about')], 'The menu, entry 2: "about" is in the menu at this level already.'];
        yield 'deeper than the theme draws' => [[$link('About', [$link('Team', [$link('Ada')])])], 'The menu, entry 1, entry 1: the theme draws this menu 2 levels deep.', 2];
        yield 'too many' => [array_map(static fn (int $i): array => $link('Page '.$i), range(1, MenuTree::MAX_ITEMS + 1)), 'A menu has at most 200 entries; this one has 201.'];
    }

    #[DataProvider('menusThatCantBeStored')]
    public function testMenusThatCantBeStored(mixed $menu, string $message, int $depth = MenuTree::MAX_DEPTH): void
    {
        $this->expectException(InvalidMenuException::class);
        $this->expectExceptionMessageIsOrContains($message);

        MenuTree::fromArray($menu, $depth);
    }

    public function testTheSameNameIsFineAtAnotherLevel(): void
    {
        $tree = MenuTree::fromArray([['target' => ['url' => '/about'], 'title' => 'About', 'children' => [['target' => ['url' => '/about/us'], 'title' => 'About']]]]);

        self::assertSame(2, $tree->count());
    }

    public function testHowDeepItGoes(): void
    {
        $link = static fn (string $title, array $children = []): array => ['target' => ['url' => '/'.strtolower($title)], 'title' => $title, 'children' => $children];

        self::assertSame(0, new MenuTree()->depth());
        self::assertSame(1, MenuTree::fromArray([$link('A'), $link('B')])->depth());
        self::assertSame(3, MenuTree::fromArray([$link('A'), $link('B', [$link('C'), $link('D', [$link('E')])])])->depth());
    }
}
