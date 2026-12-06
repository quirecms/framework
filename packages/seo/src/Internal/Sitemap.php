<?php

declare(strict_types=1);

namespace Quire\Seo\Internal;

use Quire\PublicUrl\PublicUrl;
use Quire\PublicUrl\PublicUrls;
use Quire\Seo\SeoSettings;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The sitemap's files: the site's public pages (core's PublicUrls, listed as a visitor), each
 * provider's in files of at most 50,000. Made in one pass and kept for ten minutes, so crawlers don't
 * query the whole site on each fetch; dropped as soon as content, a setting or a permission changes
 * (ForgetSitemap).
 *
 * @internal
 */
final readonly class Sitemap
{
    public const string CACHE_KEY = 'quire_seo.sitemap';

    private const int LIFETIME = 600;

    public function __construct(
        private PublicUrls $urls,
        private CacheInterface $cache,
    ) {
    }

    /**
     * @return array<string, list<list<PublicUrl>>> Each provider's files, by its key
     */
    public function files(): array
    {
        // The version changes when it's forgotten
        $version = $this->cache->get(self::CACHE_KEY.'.version', static function (ItemInterface $item): string {
            $item->expiresAfter(self::LIFETIME * 12);

            return bin2hex(random_bytes(6));
        });

        /* @var array<string, list<list<PublicUrl>>> */
        return $this->cache->get(self::CACHE_KEY.'.'.$version, function (ItemInterface $item): array {
            $item->expiresAfter(self::LIFETIME);

            return array_map(static fn (array $urls): array => array_chunk($urls, SeoSettings::URLS_PER_FILE), $this->urls->all());
        });
    }

    public function forget(): void
    {
        $this->cache->delete(self::CACHE_KEY.'.version');
    }
}
