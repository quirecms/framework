<?php

declare(strict_types=1);

namespace Quire\Admin\Unsaved;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Says in an admin page that its answer is an error (a status from 400), so unsaved.js knows that a form the browser
 * sent itself wasn't saved. Not every browser tells a page's scripts the status it came with.
 *
 * @internal
 */
#[AsEventListener]
final readonly class RefusedPageListener
{
    /** The start of _unsaved.html.twig, which every page of the admin has once */
    private const string TEMPLATE = '<template id="quire-unsaved"';

    public function __invoke(ResponseEvent $event): void
    {
        $response = $event->getResponse();

        if (!$event->isMainRequest() || $response->getStatusCode() < 400) {
            return;
        }

        $content = $response->getContent();

        if (\is_string($content) && str_contains($content, self::TEMPLATE)) {
            $response->setContent(str_replace(self::TEMPLATE, self::TEMPLATE.' data-refused', $content));
        }
    }
}
