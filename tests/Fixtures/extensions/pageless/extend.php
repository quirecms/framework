<?php

declare(strict_types=1);

use Quire\Content\Type\Capability;
use Quire\Extend;
use Quire\Fixtures\Pageless\ManualController;
use Quire\Fixtures\Pageless\ManualUrls;

/*
 * A test extension with content that isn't pages: contributors are named as the papers' authors, and
 * have no pages of their own (tests/Acceptance/ContentWithoutPageTest.php). Manuals have pages at URLs this
 * extension gives and serves, by product and path (tests/Acceptance/ContentUrlsTest.php).
 */
return [
    new Extend\ContentType('contributor')
        ->label('Contributor', 'Contributors')
        ->pages(false),

    new Extend\ContentType('paper')
        ->label('Paper', 'Papers')
        ->capabilities(Capability::LISTABLE, Capability::SEARCHABLE)
        ->permalink('/papers/{slug}')
        ->field('by', 'relation', options: ['types' => ['contributor']], label: 'Authors'),

    new Extend\ContentType('manual')
        ->label('Manual', 'Manuals')
        ->capabilities(Capability::SEARCHABLE)
        ->urls(ManualUrls::class)
        ->field('product', 'string', filterable: true)
        ->field('path', 'string', filterable: true)
        ->field('older', 'bool', default: false),

    new Extend\Routes()
        ->get('/manuals/{product}/{path}', 'fixture_manual', ManualController::class, requirements: ['product' => '[a-z0-9-]+', 'path' => '[a-z0-9-]+(?:/[a-z0-9-]+)*']),
];
