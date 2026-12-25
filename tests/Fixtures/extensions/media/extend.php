<?php

declare(strict_types=1);

use Quire\Extend;

/*
 * A test extension with file fields: a publication with a PDF (withheld when it's gated) and a cover image, and a person
 * with a photo that's only for editors; and a leaflet on the pages fixture's notices. A brochure has files for
 * everyone, which the library takes, except the sketch's, and needs its cover.
 */
return [
    new Extend\ContentType('publication')
        ->label('Publication')
        ->capabilities('revisions', 'listable')
        ->field('pdf', 'quire-media.file', options: ['accept' => ['pdf'], 'maxSize' => 1], withheld: 'gated')
        ->field('gated', 'bool', default: false, label: 'Ask for an email before the PDF')
        ->field('cover', 'quire-media.file', options: ['accept' => ['image']])
        ->field('notes', 'quire-media.file', options: ['accept' => ['pdf', 'image'], 'private' => true])
        ->permalink('/publications/{slug}'),

    new Extend\ContentType('brochure')
        ->label('Brochure')
        ->capabilities('revisions', 'listable', 'scheduling')
        ->field('cover', 'quire-media.file', options: ['accept' => ['image']], required: true)
        ->field('back', 'quire-media.file', options: ['accept' => ['image']])
        ->field('handout', 'quire-media.file', options: ['accept' => ['pdf'], 'maxSize' => 1])
        ->field('sketch', 'quire-media.file', options: ['accept' => ['image'], 'library' => false])
        ->permalink('/brochures/{slug}'),

    // The pages fixture's notices, some for members only (an extension's visibility rule)
    Extend\ContentType::existing('notice')
        ->field('leaflet', 'quire-media.file', options: ['accept' => ['pdf']], withheld: 'leaflet_gated')
        ->field('leaflet_gated', 'bool', default: false),
];
