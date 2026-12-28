<?php

declare(strict_types=1);

namespace Quire\Search\Internal\Http;

use Psr\Cache\CacheItemPoolInterface;
use Quire\Content\Content;
use Quire\Content\Permalink\Permalinks;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Search\Internal\Searcher;
use Quire\Search\Internal\SearchGroups;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Twig\Environment;
use Twig\Markup;

/**
 * "/search?q=…&type=…&page=…": the search page. Plain links and a form, so it works without JavaScript and
 * a search can be bookmarked; search engines don't index it. Results follow what the viewer may see.
 *
 * @internal
 */
final readonly class SearchController
{
    public const string ROUTE = 'quire_search';

    public const int MAX_LENGTH = 200;

    public const int MAX_PAGE = 50;

    /** Searches a minute from one address: full-text search is the costliest thing anyone may ask */
    public const int LIMIT = 30;

    private RateLimiterFactory $limiter;

    public function __construct(
        private Searcher $searcher,
        private SearchGroups $groups,
        private ContentTypeRegistry $types,
        private Permalinks $permalinks,
        private Environment $twig,
        #[Autowire(service: 'cache.app')]
        CacheItemPoolInterface $cache,
        LockFactory $locks,
    ) {
        $this->limiter = new RateLimiterFactory(['id' => 'quire_search', 'policy' => 'sliding_window', 'limit' => self::LIMIT, 'interval' => '1 minute'], new CacheStorage($cache), $locks);
    }

    public function __invoke(Request $request): Response
    {
        $terms = trim(preg_replace('/\s+/u', ' ', $request->query->getString('q')) ?? '');
        $groups = $this->groups->all();
        $group = \array_key_exists($request->query->getString('type'), $groups) ? $request->query->getString('type') : null;
        $page = filter_var($request->query->get('page', '1'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_PAGE]]);
        $page = \is_int($page) ? $page : 1;
        $context = ['q' => $terms, 'type' => $group, 'groups' => $groups, 'counts' => [], 'results' => null, 'problem' => null, 'max_length' => self::MAX_LENGTH];

        if ('' === $terms) {
            return $this->render($context);
        }

        if (mb_strlen($terms) > self::MAX_LENGTH) {
            return $this->render([...$context, 'problem' => 'too_long'], Response::HTTP_BAD_REQUEST);
        }

        if (!$this->limiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            return $this->render([...$context, 'problem' => 'too_often'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $found = $this->searcher->page($terms, $group, $page);

        return $this->render([
            ...$context,
            'counts' => $this->searcher->counts($terms),
            'results' => [
                'items' => array_map(fn (Content $item): array => [
                    'item' => $item,
                    'url' => $this->permalinks->url($item),
                    'kind' => $this->types->get($item->type)->label,
                    // HTML with the terms in <mark>, escaped by core
                    'snippet' => $item->attribute('search_snippet') instanceof Markup ? $item->attribute('search_snippet') : null,
                ], $found->items),
                'page' => $found->page,
                'pages' => min($found->pageCount(), self::MAX_PAGE),
                'total' => $found->total,
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(array $context, int $status = Response::HTTP_OK): Response
    {
        $response = new Response($this->twig->render('@quire_search/search.html.twig', $context), $status);
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
