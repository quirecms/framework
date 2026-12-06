<?php

declare(strict_types=1);

namespace Quire\Seo\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\Seo\Internal\RobotsRules;

/**
 * The site's own robots.txt rules: groups of User-agent, Allow and Disallow lines, comments and blank
 * lines, and nothing else.
 */
final class RobotsRulesTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function valid(): iterable
    {
        yield 'none' => [''];
        yield 'one group' => ["User-agent: *\nDisallow: /drafts/"];
        yield 'groups, comments, blank lines, Windows newlines' => ["# Ours\r\nUser-agent: Googlebot\r\nUser-agent: Bingbot\r\nAllow: /\r\n\r\nUser-agent: GPTBot   # AI\r\nDisallow: /"];
        yield 'any case, no space, wildcards' => ["user-agent:*\ndisallow:/*.pdf$\nallow:"];
        yield 'an empty Disallow' => ["User-agent: *\nDisallow:"];
    }

    /**
     * @return iterable<string, array{string, non-empty-string}>
     */
    public static function invalid(): iterable
    {
        yield 'a sitemap' => ["User-agent: *\nSitemap: https://evil.test/sitemap.xml", 'Line 2: leave out "Sitemap:"'];
        yield 'a crawl delay' => ["User-agent: *\nCrawl-delay: 10", 'Line 2 isn\'t a rule'];
        yield 'a rule before any group' => ['Disallow: /', 'Line 1: a rule belongs to a group'];
        yield 'an empty user agent' => ["User-agent:\nDisallow: /", 'Line 1: "User-agent:" names a crawler'];
        yield 'a path without a slash' => ["User-agent: *\nDisallow: drafts", 'Line 2: a path starts with "/"'];
        yield 'a space in a value' => ["User-agent: *\nDisallow: /a b", 'Line 2 isn\'t a rule'];
        yield 'text' => ['Hello', 'Line 1 isn\'t a rule'];
        yield 'HTML' => ["User-agent: *\n<script>", 'Line 2 isn\'t a rule'];
        yield 'a control character' => ["User-agent: *\nDisallow: /a\x01", 'Line 2 isn\'t a rule'];
        yield 'a value past the limit' => ["User-agent: *\nDisallow: /".str_repeat('a', 500), 'Line 2 isn\'t a rule'];
        yield 'too many lines' => ["User-agent: *\n".str_repeat("Disallow: /a\n", 200), 'At most 200 lines.'];
    }

    #[DataProvider('valid')]
    public function testValid(string $rules): void
    {
        self::assertNull(RobotsRules::violation($rules));
    }

    /**
     * @param non-empty-string $message
     */
    #[DataProvider('invalid')]
    public function testInvalid(string $rules, string $message): void
    {
        self::assertStringStartsWith($message, (string) RobotsRules::violation($rules));
    }

    public function testLinesAsRobotsTxtGetsThem(): void
    {
        self::assertSame(['User-agent: *', 'Disallow: /x', '', '# end'], RobotsRules::lines("  \r\nUser-agent: *  \r\nDisallow: /x\n\n# end\n\n"));
        self::assertSame([], RobotsRules::lines(" \n "));
    }
}
