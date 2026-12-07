<?php

declare(strict_types=1);

namespace Quire\Tests\PublicUrl;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\PublicUrl\PublicUrls;

/**
 * A provider's path is checked against RFC 3986's path characters: an extension can't list another
 * site's address, a query, or text the sitemap's XML would have to carry as it is.
 */
final class PublicUrlPathTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function valid(): iterable
    {
        yield 'the homepage' => ['/'];
        yield 'a page' => ['/newsletter'];
        yield 'nested' => ['/docs/0.6/install'];
        yield 'encoded' => ['/%D0%B1%D0%BB%D0%BE%D0%B3'];
        yield 'sub-delims, colon and at' => ["/a-b_c.d~e!f\$g&h'i(j)k*l+m,n;o=p:q@r"];
        yield 'a trailing slash' => ['/docs/'];
        yield 'at the limit' => ['/'.str_repeat('a', 1999)];
        yield 'dots inside a segment' => ['/docs/0.6/..hidden/file..txt/...'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalid(): iterable
    {
        yield 'empty' => [''];
        yield 'relative' => ['newsletter'];
        yield 'another site, scheme-relative' => ['//evil.test/x'];
        yield 'another site, absolute' => ['https://evil.test/x'];
        yield 'a backslash' => ['/\\evil.test'];
        yield 'not encoded' => ['/été'];
        yield 'a space' => ['/a b'];
        yield 'a newline' => ["/a\nb"];
        yield 'a NUL' => ["/a\0b"];
        yield 'a query' => ['/search?q=x'];
        yield 'a fragment' => ['/page#top'];
        yield 'a bad escape' => ['/%zz'];
        yield 'half an escape' => ['/%4'];
        yield 'XML' => ['/<loc>x</loc>'];
        yield 'a quote' => ['/"x"'];
        yield 'past the limit' => ['/'.str_repeat('a', 2000)];
        yield 'a dot segment' => ['/docs/./install'];
        yield 'a parent segment' => ['/docs/../admin'];
        yield 'a trailing parent segment' => ['/docs/..'];
        yield 'an encoded parent segment' => ['/docs/%2E%2e/admin'];
        yield 'a half-encoded dot segment' => ['/docs/.%2e'];
    }

    #[DataProvider('valid')]
    public function testValid(string $path): void
    {
        self::assertTrue(PublicUrls::isValidPath($path));
    }

    #[DataProvider('invalid')]
    public function testInvalid(string $path): void
    {
        self::assertFalse(PublicUrls::isValidPath($path));
    }

    public function testCoreEncodesItsOwnPaths(): void
    {
        self::assertSame('/%D0%B1%D0%BB%D0%BE%D0%B3/%D0%B7%D0%B4%D1%80%D0%B0%D0%B2%D0%BE', PublicUrls::encodePath('/блог/здраво'));
        self::assertSame('/blog/hello-world', PublicUrls::encodePath('/blog/hello-world'));
        self::assertTrue(PublicUrls::isValidPath(PublicUrls::encodePath('/блог/a b')));
    }
}
