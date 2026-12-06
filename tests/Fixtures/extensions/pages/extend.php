<?php

declare(strict_types=1);

use Quire\Extend;
use Quire\Fixtures\Pages\BrokenUrls;
use Quire\Fixtures\Pages\HideMembersNotices;
use Quire\Fixtures\Pages\PageUrls;

/*
 * A test extension for what lists the site's public pages: a provider of its own pages (with paths that
 * aren't valid among them), one that fails, and a type whose visibility rule depends on who's signed in.
 * And an email of its own, for the mail API: @fixture_pages/email/hello.
 */
return [
    new Extend\Services()
        ->autoload('Quire\\Fixtures\\Pages\\', __DIR__.'/src'),

    new Extend\ContentType('notice')
        ->label('Notice')
        ->capabilities('listable')
        ->field('audience', 'string', filterable: true)
        ->permalink('/notices/{slug}'),

    new Extend\Query()
        ->visibility(HideMembersNotices::class, types: ['notice']),

    new Extend\Views()
        ->namespace('fixture_pages', __DIR__.'/templates'),

    new Extend\PublicUrls()
        ->provider('fixture-pages', PageUrls::class)
        ->provider('fixture-broken', BrokenUrls::class),
];
