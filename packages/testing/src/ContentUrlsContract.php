<?php

declare(strict_types=1);

namespace Quire\Testing;

use Quire\Content\Content;
use Quire\Content\Permalink\PermalinkResolver;
use Quire\Content\Permalink\Permalinks;
use Quire\Content\Permalink\Resolution;
use Quire\Theme\Navigation\Navigation;

/**
 * Proves that a type's URLs ({@see \Quire\Content\Permalink\ContentUrlsInterface}) and the routes that serve
 * them agree: each item's URL answers with that item, a URL one segment off answers 404, no permalink
 * pattern claims the URL for another item, and an item's page says noindex exactly when it isn't listed. If
 * they drift, the sitemap, feeds and search link to pages that aren't there, or list pages that ask not to be
 * indexed.
 *
 *     final class DocsTest extends ExtensionTestCase
 *     {
 *         use ContentUrlsContract;
 *
 *         public function testUrls(): void
 *         {
 *             $this->assertUrlsServeTheirItems([$install, $upgrade], static fn (string $path): array => [
 *                 str_replace('/1.2.0/', '/9.9.9/', $path),
 *                 $path.'-x',
 *             ]);
 *         }
 *     }
 *
 * @experimental Until a second extension gives its type's URLs
 *
 * @phpstan-require-extends ExtensionTestCase
 */
trait ContentUrlsContract
{
    /**
     * @param list<Content>                           $items      published items whose pages the routes serve
     * @param \Closure(string, Content): list<string> $nearMisses given an item's path: paths one segment off it
     *                                                            (another version, product or page), which must answer 404
     */
    protected function assertUrlsServeTheirItems(array $items, \Closure $nearMisses): void
    {
        self::assertNotSame([], $items, 'The contract needs items to check.');
        $permalinks = $this->service(Permalinks::class);
        $patterns = $this->service(PermalinkResolver::class);

        foreach ($items as $item) {
            $path = $permalinks->path($item);

            $this->client->request('GET', $path);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), \sprintf('%s, the URL of "%s", answers 200.', $path, $item->title));
            $listed = $permalinks->isListed($item);
            self::assertSame(!$listed, self::saysNoindex($this->client->getResponse()), \sprintf($listed ? '%s is listed, so its page doesn\'t say noindex: the sitemap and the page would contradict each other.' : '%s isn\'t listed, so its page says noindex.', $path));
            $served = $this->client->getRequest()->attributes->get(Navigation::CONTENT_ATTRIBUTE);
            self::assertSame($item->id, $served instanceof Content ? $served->id : null, \sprintf('%s serves "%s", and marks it as the request\'s content.', $path, $item->title));

            $claimed = $patterns->resolve($path);
            $claimedId = Resolution::CONTENT === $claimed?->kind ? $claimed->content?->id : null;
            self::assertTrue(null === $claimed || $claimedId === $item->id, \sprintf('No permalink pattern claims %s for something else.', $path));

            $misses = $nearMisses($path, $item);
            self::assertNotSame([], $misses, \sprintf('The contract needs near misses of %s.', $path));
            foreach ($misses as $miss) {
                self::assertNotSame($path, $miss, 'A near miss differs from the item\'s own path.');
                $this->client->request('GET', $miss);
                self::assertSame(404, $this->client->getResponse()->getStatusCode(), \sprintf('%s, one segment off %s, answers 404 and serves nothing else.', $miss, $path));
            }
        }
    }

    /**
     * Whether a page asks not to be indexed, by its X-Robots-Tag header or its robots meta tag.
     */
    private static function saysNoindex(\Symfony\Component\HttpFoundation\Response $response): bool
    {
        if (str_contains(strtolower((string) $response->headers->get('X-Robots-Tag')), 'noindex')) {
            return true;
        }
        $body = \Dom\HTMLDocument::createFromString((string) $response->getContent(), \LIBXML_NOERROR);
        foreach ($body->querySelectorAll('meta[name="robots" i], meta[name="googlebot" i]') as $meta) {
            if (str_contains(strtolower((string) $meta->getAttribute('content')), 'noindex')) {
                return true;
            }
        }

        return false;
    }
}
