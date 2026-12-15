<?php

declare(strict_types=1);

use Quire\Content\Type\Capability;
use Quire\Extend;

/*
 * A demo extension, installed only in this repository's development: a type whose items come in kinds,
 * each with its own fields, so the browser tests can work the editor by kind (quire:demo:seed writes a
 * few items when it's enabled).
 */
return [
    new Extend\ContentType('publication')
        ->label('Publication', 'Publications')
        ->capabilities(Capability::REVISIONS, Capability::LISTABLE, Capability::EXCERPT)
        ->permalink('/publications/{slug}')
        ->field('kind', 'enum', required: true, choices: ['Paper', 'Whitepaper', 'Technical note', 'Case study'], label: 'Kind')
        ->field('doi', 'string', required: true, label: 'DOI', group: 'Paper')
        ->field('venue', 'string', label: 'Venue', group: 'Paper')
        ->field('year', 'int', min: 1900, max: 2100, label: 'Year', group: 'Paper')
        ->field('authors', 'list', label: 'Authors', group: 'Paper')
        ->field('audience', 'string', label: 'Audience', group: 'Whitepaper')
        ->field('pages', 'int', min: 1, label: 'Pages', group: 'Whitepaper')
        ->field('verified_against', 'string', label: 'Verified against', group: 'Technical note')
        ->field('reading_time', 'int', min: 1, label: 'Reading time (minutes)', group: 'Technical note')
        ->field('client', 'string', label: 'Client', group: 'Case study')
        ->field('outcome', 'text', label: 'Outcome', group: 'Case study')
        // Typed into: a list of at most 2
        ->field('related', 'relation', label: 'Related publications', options: ['types' => ['publication'], 'limit' => 2])
        ->field('accent', 'string', label: 'Accent colour', group: 'Cover')
        ->field('cover_note', 'string', label: 'Cover note', group: 'Cover')
        ->group('Paper', label: 'Paper details', onlyWhen: ['kind' => ['Paper']])
        ->group('Whitepaper', onlyWhen: ['kind' => ['Whitepaper']])
        ->group('Technical note', onlyWhen: ['kind' => ['Technical note']])
        ->group('Case study', onlyWhen: ['kind' => ['Case study']]),
];
