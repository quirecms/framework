<?php

declare(strict_types=1);

use Quire\Extend;

/*
 * A test extension with file fields: a publication with a private PDF and a cover image, and a person
 * with a photo that's only for editors.
 */
return [
    new Extend\ContentType('publication')
        ->label('Publication')
        ->capabilities('revisions', 'listable')
        ->field('pdf', 'quire-media.file', options: ['accept' => ['pdf'], 'maxSize' => 1])
        ->field('cover', 'quire-media.file', options: ['accept' => ['image']])
        ->field('notes', 'quire-media.file', options: ['accept' => ['pdf', 'image'], 'private' => true])
        ->permalink('/publications/{slug}'),
];
