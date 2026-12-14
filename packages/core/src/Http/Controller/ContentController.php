<?php

declare(strict_types=1);

namespace Quire\Http\Controller;

use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Quire\Content\Content;
use Quire\Content\ContentRenderer;
use Quire\Content\ContentRepository;
use Quire\Content\Event\ContentViewing;
use Quire\Content\Internal\AtomFeed;
use Quire\Content\Permalink\Internal\Homepage;
use Quire\Content\Permalink\PermalinkResolver;
use Quire\Content\Permalink\Permalinks;
use Quire\Content\Permalink\Resolution;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Http\SiteAddress;
use Quire\Permission\Internal\ContentAbilities;
use Quire\Permission\Internal\Viewer;
use Quire\Settings\Settings;
use Quire\Theme\Navigation\Navigation;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

/**
 * Serves the homepage, content items and listings at the URLs the permalink settings define.
 *
 * Its routes match after all others, so routes of the application and of extensions always win.
 *
 * @internal
 */
#[AsController]
final readonly class ContentController
{
    private const int MAX_PER_PAGE = 100;

    /** A listing's Atom feed is at its address with this added, e.g. /blog/feed.atom */
    public const string FEED_SUFFIX = '/feed.atom';

    public function __construct(
        private PermalinkResolver $resolver,
        private Permalinks $permalinks,
        private ContentRepository $content,
        private ContentRenderer $renderer,
        private ContentTypeRegistry $types,
        private Settings $settings,
        private Environment $twig,
        private EventDispatcherInterface $dispatcher,
        private Homepage $homepage,
        private HttpKernelInterface $kernel,
        private LoggerInterface $logger,
        private LocaleSwitcher $locales,
        private Viewer $viewer,
        private ClockInterface $clock,
        private AtomFeed $feeds,
        private SiteAddress $address,
    ) {
    }

    public function home(Request $request): Response
    {
        $target = $this->homepage->target();

        return match (true) {
            null !== $target->problem => $this->welcome($target->reason),
            $target->page instanceof Content => $this->single($request, $target->page),
            'route' === $target->kind => $this->kernel->handle($request->duplicate(attributes: $target->route), HttpKernelInterface::SUB_REQUEST),
            'edition' === $target->kind => $this->homepageEdition($request, $target->type),
            default => $this->listing($request, $target->type, isHome: true),
        };
    }

    public function show(Request $request, string $path): Response
    {
        if (str_ends_with('/'.$path, self::FEED_SUFFIX)) {
            $type = $this->feedType(substr('/'.$path, 0, -\strlen(self::FEED_SUFFIX)));

            if (null !== $type) {
                return $this->feed($request, $type);
            }
        }

        $resolution = $this->resolver->resolve('/'.$path) ?? throw new NotFoundHttpException(\sprintf('Nothing is published at "/%s".', $path));

        return match ($resolution->kind) {
            Resolution::REDIRECT => $this->redirect($request, (string) $resolution->url, $resolution->status),
            Resolution::LISTING => $this->listing($request, (string) $resolution->type, isHome: false),
            default => $this->single($request, $resolution->content ?? throw new \LogicException('A content resolution has an item.')),
        };
    }

    private function single(Request $request, Content $content): Response
    {
        if (!$this->viewer->canViewType($content->type)) {
            throw $this->denied(ContentAbilities::name($content->type, 'view'));
        }

        // Only those who may preview unpublished items get here with one.
        $preview = !$content->isPublic($this->clock->now());

        // The page is in the item's language, which a translation may have.
        $request->setLocale($content->locale);
        $this->locales->setLocale($content->locale);

        $event = new ContentViewing($content, $request);
        $this->dispatcher->dispatch($event);

        if ($event->isDenied()) {
            throw new NotFoundHttpException('A listener denied viewing the item.');
        }

        // Which item the page shows, for what's read around it (the navigation's current item)
        $request->attributes->set(Navigation::CONTENT_ATTRIBUTE, $content);

        $template = $this->twig->resolveTemplate([
            \sprintf('content/%s/%s.html.twig', $content->type, $content->slug),
            \sprintf('content/%s/single.html.twig', $content->type),
            'content/single.html.twig',
        ]);

        $response = new Response($template->render([
            ...$event->variables(),
            'content' => $content,
            'type' => $this->types->get($content->type),
            'body' => $this->renderer->body($content),
            'canonical_url' => $this->permalinks->url($content, UrlGeneratorInterface::ABSOLUTE_URL),
            'preview' => $preview,
        ]));

        if ($preview) {
            // A preview is for the people who may see it: never cached, never indexed.
            $response->headers->set('Cache-Control', 'private, no-store');
            $response->headers->set('X-Robots-Tag', 'noindex');
        }

        return $response;
    }

    private function listing(Request $request, string $type, bool $isHome, bool $edition = false): Response
    {
        if (!$this->viewer->canViewType($type)) {
            throw $this->denied(ContentAbilities::name($type, 'view'));
        }

        $page = 1;
        $requested = $request->query->get('page');

        if (null !== $requested) {
            if (1 !== preg_match('/^[1-9][0-9]{0,8}$/', $requested)) {
                throw new NotFoundHttpException('The page number isn\'t valid.');
            }

            $page = (int) $requested;

            if (1 === $page) {
                return $this->redirect($request, $this->permalinks->listingUrl($type), 301, keepQuery: false);
            }
        }

        $definition = $this->types->get($type);
        $perPage = max(1, min(self::MAX_PER_PAGE, $this->settings->getInt('quire.content.per_page')));
        $items = $this->content->query($type)
            ->locale($this->settings->getString('site.locale'))
            ->orderBy($definition->sortField, $definition->sortDirection)
            ->paginate($page, $perPage);

        if ($page > 1 && $items->isOutOfRange()) {
            throw new NotFoundHttpException(\sprintf('The list has only %d page(s).', $items->pageCount()));
        }

        $template = $this->twig->resolveTemplate([
            \sprintf('content/%s/list.html.twig', $type),
            'content/list.html.twig',
        ]);

        return new Response($template->render([
            'type' => $definition,
            'page' => $items,
            'is_home' => $isHome,
            'edition' => $edition,
            // The edition is its own page, not the list's first: the list keeps its own address
            'canonical_url' => $edition ? $this->permalinks->homeUrl(UrlGeneratorInterface::ABSOLUTE_URL) : $this->permalinks->listingUrl($type, $page, UrlGeneratorInterface::ABSOLUTE_URL),
            'previous_url' => $items->hasPreviousPage() ? $this->permalinks->listingUrl($type, $page - 1) : null,
            'next_url' => $items->hasNextPage() ? $this->permalinks->listingUrl($type, $page + 1) : null,
        ]));
    }

    /**
     * The type whose listing is at this path (the homepage's for ""), or null.
     */
    private function feedType(string $listingPath): ?string
    {
        $resolution = '' === $listingPath ? null : $this->resolver->resolve($listingPath);
        $type = Resolution::LISTING === $resolution?->kind ? (string) $resolution->type : $this->settings->getString('site.homepage_listing');

        // Only at the listing's own address: a feed has one.
        return rtrim((string) $this->permalinks->listingPath($type), '/') === $listingPath ? $type : null;
    }

    /**
     * The listing's newest items, as the listing shows them to the same reader.
     */
    private function feed(Request $request, string $type): Response
    {
        if (!$this->viewer->canViewType($type)) {
            throw $this->denied(ContentAbilities::name($type, 'view'));
        }

        $definition = $this->types->get($type);
        $items = $this->content->query($type)
            ->locale($this->settings->getString('site.locale'))
            ->whereSql(...$this->permalinks->pageCondition())
            ->orderBy($definition->sortField, $definition->sortDirection)
            ->limit(AtomFeed::SIZE)
            ->get();

        $response = new Response($this->feeds->render(
            $definition,
            $items,
            $this->address->configured(),
            $this->settings->getString('site.title'),
            $this->settings->getString('site.locale'),
            $this->settings->getBool(AtomFeed::FULL_TEXT_SETTING),
            $this->clock->now(),
        ), Response::HTTP_OK, ['Content-Type' => AtomFeed::CONTENT_TYPE]);

        // What's in it depends on who reads it: shared caches keep only what everyone may read, as a
        // visitor who isn't signed in reads it (feed readers do), though asking who's signed in would
        // otherwise make it private.
        if ($this->viewer->isSignedIn()) {
            $response->setPrivate();
        } else {
            $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
            $response->setPublic();
            $response->setMaxAge(300);
        }

        $response->setVary('Cookie');
        $response->setEtag(hash('xxh128', (string) $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }

    /**
     * The homepage as an edition of a type's newest items (a theme lays it out: the default theme leads
     * with the newest post), with the type's whole list at its own address from page 1. Its pages are
     * the list's, so "/?page=2" goes there.
     */
    private function homepageEdition(Request $request, string $type): Response
    {
        $requested = $request->query->get('page');

        if (null !== $requested) {
            $page = 1 === preg_match('/^[1-9][0-9]{0,8}$/', $requested) ? (int) $requested : 1;

            // Temporary: it follows the homepage setting, and a kept 301 would loop if the site went back to "listing"
            return $this->redirect($request, $page > 1 ? $this->permalinks->listingUrl($type, $page) : $this->permalinks->homeUrl(), 302, keepQuery: false);
        }

        return $this->listing($request, $type, isHome: true, edition: true);
    }

    /**
     * Shown when the homepage settings point nowhere, so the site still responds.
     */
    private function welcome(string $problem): Response
    {
        $this->logger->warning('Quire shows its welcome page instead of the homepage: {problem} Check the "site.homepage" settings.', ['problem' => $problem]);

        return new Response($this->twig->render('@Quire/home.html.twig'));
    }

    /**
     * Refused through Symfony's security: the firewall asks visitors to sign in (on Quire's sign-in page,
     * or the host application's) and brings them back; signed-in users get 403.
     */
    private function denied(string $ability): AccessDeniedException
    {
        $exception = new AccessDeniedException('The user may not view this content.');
        $exception->setAttributes([$ability]);

        return $exception;
    }

    private function redirect(Request $request, string $url, int $status, bool $keepQuery = true): RedirectResponse
    {
        $query = $request->getQueryString();

        return new RedirectResponse($keepQuery && null !== $query && !str_contains($url, '?') ? $url.'?'.$query : $url, $status);
    }
}
