<?php

declare(strict_types=1);

/*
 * The CI's site with file fields on posts (quire/media), to check the editor's file control.
 */
return [
    new Quire\Extend\Assets()->entrypoint('app'),

    Quire\Extend\ContentType::existing('post')
        ->field('cover', 'quire-media.file', options: ['accept' => ['image']])
        ->field('attachment', 'quire-media.file', options: ['accept' => ['pdf'], 'private' => true]),
];
