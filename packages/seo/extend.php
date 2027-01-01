<?php

declare(strict_types=1);

use Quire\Admin\Extend\Admin;
use Quire\Extend;
use Quire\Seo\Internal\Admin\RobotsStatement;
use Quire\Seo\Internal\Admin\SearchController;
use Quire\Seo\Internal\Admin\SearchStatements;
use Quire\Seo\Internal\Http\RobotsController;
use Quire\Seo\Internal\Http\SitemapController;
use Quire\Seo\SeoSettings;

/*
 * Search and sharing: a sitemap of the pages anyone may see (core's public URLs, which content and
 * extensions list), kept current as content changes, and robots.txt by the host it's asked on.
 */
return [
    new Extend\Services()
        ->autoload('Quire\\Seo\\', __DIR__.'/src', exclude: [
            __DIR__.'/src/SeoSettings.php',
            // With the admin only
            __DIR__.'/src/Internal/Admin',
        ]),

    new Extend\Routes()
        ->get('/sitemap.xml', SitemapController::INDEX_ROUTE, [SitemapController::class, 'index'])
        ->get('/sitemap-{key}-{n}.xml', SitemapController::FILE_ROUTE, [SitemapController::class, 'file'], requirements: ['key' => '[a-z0-9_]+(?:-[a-z0-9_]+)*', 'n' => '[1-9][0-9]{0,5}'])
        ->get('/robots.txt', RobotsController::ROUTE, RobotsController::class),

    new Extend\Settings()
        ->define(SeoSettings::ROBOTS_RULES, 'string', '', label: 'Rules for search engines (robots.txt)', help: 'Empty: every search engine may see every page. Otherwise groups of "User-agent:" lines with "Allow:" and "Disallow:" rules, e.g. "User-agent: *" then "Disallow: /drafts/". The sitemap\'s line is added for you.', widget: 'textarea', synonyms: ['search engines', 'robots', 'noindex', 'sitemap', 'SEO', 'google', 'hide my site from google']),

    new Extend\Conditional()->whenExtensionEnabled('quire-admin', static fn (): array => [
        new Extend\Routes(group: 'admin')
            ->get('/search-engines', SearchController::ROUTE, SearchController::class),
        new Extend\Views()
            ->namespace('quire_seo', __DIR__.'/templates'),
        new Admin()
            ->menu('quire-seo.search', 'Search engines and sharing', SearchController::ROUTE, ability: SearchController::ABILITY, section: 'site', order: 15, synonyms: ['SEO', 'sitemap', 'google'])
            ->settingsOn(SearchController::ROUTE)
            ->statements(RobotsStatement::class, ability: SearchController::ABILITY)
            ->statements(SearchStatements::class, ability: SearchController::ABILITY, overview: false),
    ]),
];
