<?php

declare(strict_types=1);

namespace Quire\Admin\Site\Statement;

use Quire\Admin\Site\SettingHomes;
use Quire\Admin\Site\SiteStatement;
use Quire\Admin\Site\SiteStatementsInterface;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Permalink\Permalinks;
use Quire\Settings\Settings;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Whether the homepage shows what it's set to. Nothing to say while it does.
 *
 * @internal
 */
final readonly class HomepageStatement implements SiteStatementsInterface
{
    public function __construct(
        private Settings $settings,
        private Permalinks $permalinks,
        private ContentRepository $content,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {
    }

    public function statements(): iterable
    {
        $shows = $this->settings->getString('site.homepage');

        if ('edition' === $shows && 'edition' !== $this->permalinks->homepage()) {
            yield $this->attention('**The homepage is a plain list:** the theme in use draws no edition.', 'It\'s set to be an edition of the newest content.');
        } elseif ('page' === $shows) {
            $id = $this->permalinks->homepageId();
            // As the homepage looks for it: published, and not in the trash
            $page = null === $id ? null : $this->content->query('page')->where('id', '=', $id)->first();

            if (!$page instanceof Content) {
                yield $this->attention('**Visitors don\'t see your homepage:** the page it shows isn\'t published.', null);
            }
        } elseif ('route' === $shows && !$this->routeExists()) {
            yield $this->attention('**Visitors don\'t see your homepage:** the extension\'s page it shows isn\'t there.', null);
        }
    }

    private function routeExists(): bool
    {
        $route = $this->settings->get('site.homepage_route');

        try {
            return \is_string($route) && '' !== $this->urls->generate($route);
        } catch (RoutingException) {
            return false;
        }
    }

    private function attention(string $text, ?string $detail): SiteStatement
    {
        return new SiteStatement('quire-admin.homepage', SiteStatement::ATTENTION, $this->translator->trans($text, [], 'quire-admin'), null === $detail ? null : $this->translator->trans($detail, [], 'quire-admin'), [
            'label' => $this->translator->trans('Change it', [], 'quire-admin'),
            'url' => $this->urls->generate('quire_admin_settings', ['_fragment' => SettingHomes::anchor('site.homepage')]),
        ]);
    }
}
