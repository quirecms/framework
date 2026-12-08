<?php

declare(strict_types=1);

namespace Quire\Search\Internal\Twig;

use Quire\Search\Internal\Http\SearchController;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Attribute\AsTwigFunction;

/**
 * @internal
 */
final readonly class SearchExtension
{
    public function __construct(private UrlGeneratorInterface $urls)
    {
    }

    /**
     * The search page, e.g. for a header link or a search box's form action: quire_search_url(), or
     * quire_search_url('docs') to search one group.
     */
    #[AsTwigFunction(name: 'quire_search_url')]
    public function url(?string $type = null): string
    {
        return $this->urls->generate(SearchController::ROUTE, null === $type ? [] : ['type' => $type]);
    }
}
