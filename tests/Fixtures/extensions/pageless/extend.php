<?php

declare(strict_types=1);

use Quire\Content\Type\Capability;
use Quire\Extend;

/*
 * A test extension with content that isn't pages: contributors are named as the papers' authors, and
 * have no pages of their own (tests/Acceptance/ContentWithoutPageTest.php).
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
];
