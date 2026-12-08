<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Quire\Testing\ExtensionTestCase;

/**
 * Extensions' public pages, rendered in the default theme, show their messages translated. A theme's
 * layout sets its own translation domain, so a page that relies on the domain it inherits shows raw
 * messages, e.g. "{count} results".
 */
final class ExtensionPagesInThemeTest extends ExtensionTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-search', 'quire-newsletter', 'quire-forms', 'quire-privacy'];

    #[\Override]
    protected static ?string $theme = 'quire-theme-default';

    /**
     * @return iterable<string, array{string}>
     */
    public static function pages(): iterable
    {
        yield 'search' => ['/search'];
        yield 'search results' => ['/search?q=nothing'];
        yield 'newsletter signup' => ['/newsletter'];
        yield 'newsletter confirmation' => ['/newsletter/confirm/unknown-token'];
        yield 'newsletter unsubscribe' => ['/newsletter/unsubscribe/unknown-token'];
        yield 'form download' => ['/forms/download/unknown-token'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function testMessagesAreTranslated(string $url): void
    {
        $this->client->request('GET', $url);
        $response = $this->client->getResponse();

        self::assertContains($response->getStatusCode(), [200, 404, 410], $url);
        self::assertSame($url, $this->client->getRequest()->getRequestUri());
        self::assertNotSame('quire_content', $this->client->getRequest()->attributes->get('_route'), \sprintf('%s is the extension\'s page, not a missing item.', $url));
        self::assertStringContainsString('text/html', (string) $response->headers->get('Content-Type'));

        // Scripts and styles have braces of their own.
        $html = (string) preg_replace('#<(script|style)\b.*?</\1>#si', '', (string) $response->getContent());
        preg_match_all('/\{\s*[a-z_][a-z0-9_]*\s*[},]/i', $html, $raw);

        self::assertSame([], $raw[0], \sprintf('%s shows untranslated messages.', $url));
    }
}
