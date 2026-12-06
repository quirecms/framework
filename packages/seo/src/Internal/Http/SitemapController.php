<?php

declare(strict_types=1);

namespace Quire\Seo\Internal\Http;

use Quire\Content\Permalink\Permalinks;
use Quire\Http\SiteAddress;
use Quire\PublicUrl\PublicUrl;
use Quire\Seo\Internal\Sitemap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * /sitemap.xml, an index of the sitemap's files, and each file (/sitemap-<key>-<n>.xml), in the
 * sitemaps.org protocol. URLs name the site's configured address, whatever host the crawler used;
 * without one there's no sitemap. No priority or change frequency: search engines ignore them.
 *
 * @internal
 */
final readonly class SitemapController
{
    public const string INDEX_ROUTE = 'quire_seo_sitemap';

    public const string FILE_ROUTE = 'quire_seo_sitemap_file';

    private const string NAMESPACE = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    public function __construct(
        private Sitemap $sitemap,
        private SiteAddress $address,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->assertAddress();
        $xml = $this->writer();
        $xml->startElement('sitemapindex');
        $xml->writeAttribute('xmlns', self::NAMESPACE);

        foreach ($this->sitemap->files() as $key => $files) {
            foreach ($files as $index => $urls) {
                $xml->startElement('sitemap');
                $xml->writeElement('loc', $this->address->generate(self::FILE_ROUTE, ['key' => $key, 'n' => $index + 1]));
                $this->lastModified($xml, max(0, ...array_map(static fn (PublicUrl $url): int => $url->lastModified?->getTimestamp() ?? 0, $urls)));
                $xml->endElement();
            }
        }

        $xml->endElement();

        return $this->respond($request, $xml);
    }

    public function file(Request $request, string $key, string $n): Response
    {
        $this->assertAddress();
        $urls = $this->sitemap->files()[$key][(int) $n - 1] ?? throw new NotFoundHttpException(\sprintf('The sitemap has no file %s of "%s".', $n, $key));
        $root = rtrim($this->address->generate(Permalinks::HOME_ROUTE), '/');
        $xml = $this->writer();
        $xml->startElement('urlset');
        $xml->writeAttribute('xmlns', self::NAMESPACE);

        foreach ($urls as $url) {
            $xml->startElement('url');
            $xml->writeElement('loc', $root.$url->path);
            $this->lastModified($xml, $url->lastModified?->getTimestamp() ?? 0);
            $xml->endElement();
        }

        $xml->endElement();

        return $this->respond($request, $xml);
    }

    private function assertAddress(): void
    {
        if (null === $this->address->configured()) {
            throw new NotFoundHttpException('The sitemap needs the site\'s address (DEFAULT_URI).');
        }
    }

    private function writer(): \XMLWriter
    {
        $xml = new \XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');

        return $xml;
    }

    private function lastModified(\XMLWriter $xml, int $timestamp): void
    {
        if ($timestamp > 0) {
            $xml->writeElement('lastmod', gmdate('Y-m-d\TH:i:s\Z', $timestamp));
        }
    }

    private function respond(Request $request, \XMLWriter $xml): Response
    {
        $xml->endDocument();
        $response = new Response($xml->outputMemory(), headers: ['Content-Type' => 'application/xml; charset=UTF-8', 'X-Robots-Tag' => 'noindex']);
        // The same for everyone (made as a visitor), so cacheable, though asking who's signed in to
        // make it would otherwise make it private
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->setPublic();
        $response->setMaxAge(600);
        $response->setEtag(hash('xxh128', (string) $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }
}
