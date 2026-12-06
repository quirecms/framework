<?php

declare(strict_types=1);

namespace Quire\Seo;

/**
 * quire/seo's settings and names.
 *
 * @api
 */
final class SeoSettings
{
    /** The site's own rules for robots.txt, instead of letting every crawler see everything; empty for none */
    public const string ROBOTS_RULES = 'quire-seo.robots_rules';

    /** The most URLs in one sitemap file, as sitemaps.org allows */
    public const int URLS_PER_FILE = 50000;

    private function __construct()
    {
    }
}
