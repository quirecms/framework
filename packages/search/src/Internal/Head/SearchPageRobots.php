<?php

declare(strict_types=1);

namespace Quire\Search\Internal\Head;

use Quire\Head\Head;
use Quire\Head\HeadContributorInterface;
use Quire\Search\Internal\Http\SearchController;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The search page asks search engines not to index it, in the head `quire_head()` prints, so a theme's
 * own search template doesn't print the tag itself and can't print it twice. Decided by the route, not
 * by the template, so it holds whichever template renders the page.
 */
final readonly class SearchPageRobots implements HeadContributorInterface
{
    public function __construct(private RequestStack $requests)
    {
    }

    public function contribute(Head $head, array $context): void
    {
        if (SearchController::ROUTE === $this->requests->getMainRequest()?->attributes->get('_route')) {
            $head->meta('robots', 'noindex');
        }
    }
}
