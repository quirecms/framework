<?php

declare(strict_types=1);

namespace Quire\Seo\Internal\Admin;

use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Permalink\Permalinks;
use Quire\Permission\Exception\MissingAbilityException;
use Quire\Theme\Seo\SeoRenderer;
use Quire\Theme\Twig\SiteView;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * "Search engines and sharing": what search engines may do right now, how the homepage can look in a search result,
 * and the settings.
 *
 * @internal
 */
final readonly class SearchController
{
    public const string ABILITY = 'quire.settings.manage';

    public const string ROUTE = 'quire_seo_admin';

    public function __construct(
        private Security $security,
        private Environment $twig,
        private SiteView $site,
        private Permalinks $permalinks,
        private ContentRepository $content,
        private SeoRenderer $seo,
        private TranslatorInterface $translator,
    ) {
    }

    public function __invoke(): Response
    {
        if (!$this->security->isGranted(self::ABILITY)) {
            throw MissingAbilityException::of(self::ABILITY, $this->translator->trans('Changing what search engines may do takes the right to do so.', [], 'quire-seo'));
        }

        return new Response($this->twig->render('@quire_seo/admin/search.html.twig', ['extension' => 'quire-seo', 'result' => $this->homepage()]));
    }

    /**
     * The homepage as its own tags describe it: those of the page it shows, or the site's.
     *
     * @return array{host: string, title: string, site: string, description: ?string}
     */
    private function homepage(): array
    {
        $id = $this->permalinks->homepageId();
        $page = null === $id ? null : $this->content->query('page')->published()->where('id', '=', $id)->first();
        $tags = $page instanceof Content ? $this->seo->tagsFor($page) : null;

        return [
            'host' => (string) parse_url($this->site->url(), \PHP_URL_HOST),
            'title' => $tags->title ?? $this->site->title(),
            'site' => $this->site->title(),
            'description' => $tags instanceof \Quire\Theme\Seo\SeoTags ? $tags->description : ('' === $this->site->description() ? null : $this->site->description()),
        ];
    }
}
