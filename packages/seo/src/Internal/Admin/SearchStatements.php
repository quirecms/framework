<?php

declare(strict_types=1);

namespace Quire\Seo\Internal\Admin;

use Quire\Admin\Content\ContentLists;
use Quire\Admin\Content\ListState;
use Quire\Admin\Site\SiteStatement;
use Quire\Admin\Site\SiteStatementsInterface;
use Quire\Content\ContentRepository;
use Quire\Content\Status;
use Quire\Http\SiteAddress;
use Quire\Seo\Internal\Http\SitemapController;
use Quire\Seo\Internal\Sitemap;
use Quire\Translation\Labels;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What search engines find, on the page "Search engines and sharing": the sitemap, and published items whose text in a
 * search result nobody wrote.
 *
 * @internal
 */
final readonly class SearchStatements implements SiteStatementsInterface
{
    private const string EXCERPT_CHECK = 'core.excerpt';

    public function __construct(
        private Sitemap $sitemap,
        private SiteAddress $address,
        private ContentLists $lists,
        private ContentRepository $content,
        private Labels $labels,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {
    }

    public function statements(): iterable
    {
        if (null === $this->address->configured()) {
            yield new SiteStatement('quire-seo.sitemap', SiteStatement::ATTENTION, $this->trans('**There is no sitemap**, because the site\'s address isn\'t set.'), $this->trans('Whoever runs the site sets it on the server.'));
        } else {
            $count = array_sum(array_map(static fn (array $files): int => array_sum(array_map(\count(...), $files)), $this->sitemap->files()));
            yield new SiteStatement('quire-seo.sitemap', SiteStatement::OK, $this->trans('The sitemap has **{count, plural, one {# page} other {# pages}}**.', ['count' => $count]), action: [
                'label' => $this->trans('Open the sitemap'),
                'url' => $this->address->generate(SitemapController::INDEX_ROUTE),
            ]);
        }

        foreach ($this->lists->listableTypes() as $type) {
            // As it was last checked; none when the site turned the check off
            $count = $this->content->query($type->id)->published()->withIssues(check: self::EXCERPT_CHECK)->count();

            if ($count > 0) {
                yield new SiteStatement('quire-seo.excerpts.'.$type->id, SiteStatement::ATTENTION, $this->trans('{type}: **{count} without an excerpt**, so search results show the start of their text.', ['type' => $this->labels->type($type, plural: true), 'count' => $count]), action: [
                    'label' => $this->trans('Show them'),
                    'url' => $this->urls->generate('quire_admin_content', ['type' => $type->id, ...new ListState(facets: ['status' => [Status::PUBLISHED], 'checks' => [self::EXCERPT_CHECK]])->toQuery()]),
                ]);
            }
        }
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function trans(string $text, array $parameters = []): string
    {
        return $this->translator->trans($text, $parameters, 'quire-seo');
    }
}
