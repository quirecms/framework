<?php

declare(strict_types=1);

namespace Quire\PublicUrl;

use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Permalink\Permalinks;
use Quire\Content\Type\Capability;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Extend\PublicUrls as PublicUrlsExtender;
use Quire\Permission\Internal\AsVisitor;
use Quire\Permission\Internal\Viewer;
use Quire\Settings\Settings;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/**
 * The site's pages that anyone may see, for the sitemap and whatever else lists them: the homepage
 * ("home"), each list's first page ("list-<type>"), each type's items ("content-<type>"), and the pages
 * extensions list (`Extend\PublicUrls`).
 *
 * They're listed as a visitor who isn't signed in would see them, whoever's request asks: never a draft,
 * an item of a type only members may view, nor one an extension's rule shows only to some. A path that
 * isn't valid (see {@see isValidPath()}) is left out and logged, as is a provider that fails, so one
 * extension can't break the rest.
 *
 * @api
 */
final readonly class PublicUrls
{
    /** RFC 3986 path characters (pchar and "/"), with percent-encoded octets; no query or fragment */
    private const string PATH_PATTERN = '~^/(?!/)(?:[A-Za-z0-9\-._\~!$&\'()*+,;=:@/]|%[0-9A-Fa-f]{2})*$~D';

    private const int PATH_MAX = 2000;

    private const int PAGE_SIZE = 500;

    /**
     * @param list<array{key: string, class: string, owner: string}> $providers Extend\PublicUrls'
     */
    public function __construct(
        private ContentRepository $content,
        private ContentTypeRegistry $types,
        private Permalinks $permalinks,
        private Settings $settings,
        private Viewer $viewer,
        private AsVisitor $asVisitor,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[AutowireLocator(PublicUrlsExtender::TAG)]
        private ContainerInterface $services,
        #[Autowire(param: PublicUrlsExtender::PARAMETER)]
        private array $providers = [],
    ) {
    }

    /**
     * Every provider's pages, by its key, in one pass; keys with none are left out.
     *
     * @return array<string, list<PublicUrl>>
     */
    public function all(): array
    {
        return $this->asVisitor->run(function (): array {
            $all = ['home' => [new PublicUrl('/', $this->homeModified())]];
            $listable = array_keys($this->types->withCapability(Capability::LISTABLE));

            foreach (array_keys($this->types->all()) as $type) {
                if (!$this->viewer->canViewType($type)) {
                    continue;
                }

                if (\in_array($type, $listable, true) && ($list = $this->listUrl($type)) instanceof PublicUrl) {
                    $all['list-'.$type] = [$list];
                }

                $all['content-'.$type] = $this->items($type);
            }

            foreach ($this->providers as $provider) {
                $all[$provider['key']] = $this->fromProvider($provider);
            }

            return array_filter($all, static fn (array $urls): bool => [] !== $urls);
        });
    }

    /**
     * Whether a path is one a provider may list: relative to where Quire is mounted, starting with a
     * single "/", of RFC 3986's path characters only (others percent-encoded), with no query or fragment,
     * no "." or ".." segment, at most 2,000 characters.
     */
    public static function isValidPath(string $path): bool
    {
        if (\strlen($path) > self::PATH_MAX || 1 !== preg_match(self::PATH_PATTERN, $path)) {
            return false;
        }

        // No "." or ".." segment, encoded or not: a crawler would resolve it to another page
        return array_all(explode('/', $path), static fn (string $segment): bool => !\in_array(str_replace('%2e', '.', strtolower($segment)), ['.', '..'], true));
    }

    /**
     * A path with each segment percent-encoded, e.g. "/блог" → "/%D0%B1%D0%BB%D0%BE%D0%B3".
     */
    public static function encodePath(string $path): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $path)));
    }

    /**
     * @return list<PublicUrl>
     */
    private function items(string $type): array
    {
        $urls = [];
        $page = 1;

        do {
            $items = $this->content->query($type)->whereSql(...$this->permalinks->pageCondition())->orderBy('created_at')->paginate($page, self::PAGE_SIZE);

            foreach ($items->items as $item) {
                if (!$this->permalinks->isListed($item)) {
                    continue;
                }
                $path = $this->permalinks->path($item);

                // The homepage's item is listed once, as the homepage
                if ('/' !== $path) {
                    $urls[] = new PublicUrl(self::encodePath($path), $this->modified($item));
                }
            }

            ++$page;
        } while ($items->hasNextPage());

        return $urls;
    }

    /**
     * A list's first page, when it has its own address and an item to show: an empty list isn't worth
     * finding.
     */
    private function listUrl(string $type): ?PublicUrl
    {
        $path = $this->permalinks->listingPath($type);

        if (null === $path || '/' === $path) {
            return null;
        }

        $modified = $this->newest($type);

        return $modified instanceof \DateTimeImmutable ? new PublicUrl(self::encodePath($path), $modified) : null;
    }

    private function homeModified(): ?\DateTimeImmutable
    {
        $id = $this->permalinks->homepageId();

        if (null !== $id) {
            $item = $this->content->find($id);

            return $item instanceof Content && $item->isPublic($this->clock->now()) && $this->viewer->canViewType($item->type) ? $this->modified($item) : null;
        }

        $type = $this->settings->getString('site.homepage_listing');

        return 'page' !== $this->permalinks->homepage() && $this->types->has($type) && $this->viewer->canViewType($type) ? $this->newest($type) : null;
    }

    /**
     * When the newest change readers see happened in a type's list (in the site's language).
     */
    private function newest(string $type): ?\DateTimeImmutable
    {
        $query = $this->content->query($type)->locale($this->settings->getString('site.locale'));
        $dates = array_map($this->modified(...), array_filter([$query->latest()->first(), $query->orderBy('updated_at', 'desc')->first()]));

        return [] === $dates ? null : max($dates);
    }

    /**
     * @param array{key: string, class: string, owner: string} $provider
     *
     * @return list<PublicUrl>
     */
    private function fromProvider(array $provider): array
    {
        $urls = [];

        try {
            $service = $this->services->get($provider['class']);
            \assert($service instanceof PublicUrlProviderInterface);

            // Anything but a PublicUrl fails below, and the provider is left out
            foreach ($service->urls() as $url) {
                if (!self::isValidPath($url->path)) {
                    $this->logger->warning('The public URL provider "{key}" of "{owner}" listed a path that isn\'t valid, which was left out: {path}', ['key' => $provider['key'], 'owner' => $provider['owner'], 'path' => json_encode(mb_strcut($url->path, 0, 200))]);

                    continue;
                }

                $urls[] = $url;
            }
        } catch (\Throwable $e) {
            $this->logger->error('The public URL provider "{key}" of "{owner}" failed, so its pages were left out: {message}', ['key' => $provider['key'], 'owner' => $provider['owner'], 'message' => $e->getMessage(), 'exception' => $e]);

            return [];
        }

        return $urls;
    }

    /**
     * The last change readers see: when it was published, or changed since (a save that changes nothing
     * doesn't count).
     */
    private function modified(Content $item): \DateTimeImmutable
    {
        return $item->publishedAt instanceof \DateTimeImmutable ? max($item->publishedAt, $item->updatedAt) : $item->updatedAt;
    }
}
