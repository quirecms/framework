<?php

declare(strict_types=1);

namespace Quire\Seo\Internal\Admin;

use Quire\Admin\Site\SettingHomes;
use Quire\Admin\Site\SiteStatement;
use Quire\Admin\Site\SiteStatementsInterface;
use Quire\Seo\Internal\Robots;
use Quire\Seo\SeoSettings;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What robots.txt tells search engines, as it's served.
 *
 * @internal
 */
final readonly class RobotsStatement implements SiteStatementsInterface
{
    public function __construct(
        private Robots $robots,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {
    }

    public function statements(): iterable
    {
        [$tone, $text, $detail, $action] = match (true) {
            Robots::EVERYTHING === $this->robots->rules() => [SiteStatement::OK, 'Search engines **may list the site**.', null, null],
            $this->robots->keepsEveryoneAway() => [SiteStatement::ATTENTION, '**Search engines are told to stay away.**', 'robots.txt says “Disallow: /”. Right before launch; change it on launch day or the site won\'t appear in Google.', 'Change'],
            default => [SiteStatement::OK, 'Search engines follow **your own rules**.', null, 'See them'],
        };

        yield new SiteStatement('quire-seo.robots', $tone, $this->trans($text), null === $detail ? null : $this->trans($detail), null === $action ? null : [
            'label' => $this->trans($action),
            'url' => $this->urls->generate(SearchController::ROUTE, ['_fragment' => SettingHomes::anchor(SeoSettings::ROBOTS_RULES)]),
        ]);
    }

    private function trans(string $text): string
    {
        return $this->translator->trans($text, [], 'quire-seo');
    }
}
