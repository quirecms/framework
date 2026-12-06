<?php

declare(strict_types=1);

namespace Quire\Seo\Internal\Http;

use Quire\Http\SiteAddress;
use Quire\Seo\Internal\RobotsRules;
use Quire\Seo\SeoSettings;
use Quire\Settings\Settings;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /robots.txt, by the host it's asked on:
 * - the site's configured address: the site's own rules (the setting "quire-seo.robots_rules"), or
 *   every crawler may see everything, and the sitemap's address;
 * - any other name of the site (a server's own name, a copy for staging): no crawler may see anything,
 *   so search engines don't find the site twice;
 * - no address configured: every crawler may see everything, and no sitemap. Never "Disallow: /" there,
 *   or a site that didn't set its address would drop out of search.
 *
 * @internal
 */
final readonly class RobotsController
{
    public const string ROUTE = 'quire_seo_robots';

    public function __construct(
        private SiteAddress $address,
        private Settings $settings,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $text = match (true) {
            null === $this->address->configured() => "User-agent: *\nDisallow:\n",
            !$this->address->isConfiguredHost($request) => "User-agent: *\nDisallow: /\n",
            default => $this->ownRules()."\nSitemap: ".$this->address->generate(SitemapController::INDEX_ROUTE)."\n",
        };

        $response = new Response($text, headers: ['Content-Type' => 'text/plain; charset=UTF-8']);
        $response->setPublic();
        $response->setMaxAge(600);
        $response->setVary('Host');

        return $response;
    }

    private function ownRules(): string
    {
        $rules = $this->settings->getString(SeoSettings::ROBOTS_RULES);

        // Rules saved before a check that refuses them now are left out, rather than served as they are
        if (null !== RobotsRules::violation($rules) || [] === RobotsRules::lines($rules)) {
            return "User-agent: *\nDisallow:\n";
        }

        return implode("\n", RobotsRules::lines($rules))."\n";
    }
}
