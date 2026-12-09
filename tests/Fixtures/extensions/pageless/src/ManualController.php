<?php

declare(strict_types=1);

namespace Quire\Fixtures\Pageless;

use Quire\Content\ContentRepository;
use Quire\Theme\Navigation\Navigation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Serves the manuals' pages at the URLs {@see ManualUrls} gives.
 */
final readonly class ManualController
{
    public function __construct(
        private ContentRepository $content,
        private ManualUrls $urls,
    ) {
    }

    public function __invoke(Request $request, string $product, string $path): Response
    {
        $manual = $this->content->query('manual')->where('fields.product', '=', $product)->where('fields.path', '=', $path)->first()
            ?? throw new NotFoundHttpException();
        $request->attributes->set(Navigation::CONTENT_ATTRIBUTE, $manual);

        $robots = $this->urls->listed($manual) ? '' : '<meta name="robots" content="noindex">';

        return new Response('<html><head>'.$robots.'</head><body><h1>'.htmlspecialchars($manual->title).'</h1></body></html>');
    }
}
