<?php

declare(strict_types=1);

namespace Quire\Theme\Navigation\Internal;

use Quire\Csp\Csp;
use Quire\Extend\Routes;
use Quire\Http\Controller\NavigationPreviewController;
use Quire\Http\PageBar;
use Quire\Theme\Navigation\NavigationPreview;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * While someone previews the menus' drafts (see {@see NavigationPreview}), the site's pages say so, with a
 * way to stop, and are never kept by a cache: they show what nobody else may see yet. The admin's pages
 * are left alone.
 *
 * @internal
 */
final readonly class NavigationPreviewListener
{
    public function __construct(
        private NavigationPreview $preview,
        private CsrfTokenManagerInterface $csrf,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private Csp $csp,
    ) {
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -64)]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || Routes::ADMIN === $request->attributes->get(Routes::GROUP_ATTRIBUTE) || !$this->preview->active()) {
            return;
        }

        $response = $event->getResponse();
        $response->headers->set('Cache-Control', 'private, no-store');
        $content = $response->getContent();

        if (false === $content || $response->isRedirection() || !str_contains($response->headers->get('Content-Type', 'text/html'), 'html') || 1 !== preg_match('/<body\b[^>]*>/i', $content, $match, \PREG_OFFSET_CAPTURE)) {
            return;
        }

        $position = $match[0][1] + \strlen($match[0][0]);
        $bar = PageBar::html(
            'quire-navigation-preview',
            $this->translator->trans('Menu preview', [], 'quire'),
            $this->translator->trans('You’re previewing the menus’ drafts: only you see them.', [], 'quire'),
            $this->urls->generate(NavigationPreviewController::STOP_ROUTE),
            $this->csrf->getToken(NavigationPreviewController::CSRF_TOKEN)->getValue(),
            $request->getRequestUri(),
            $this->translator->trans('Stop the preview', [], 'quire'),
            $this->csp->nonce($request),
        );
        $response->setContent(substr($content, 0, $position).$bar.substr($content, $position));
    }
}
