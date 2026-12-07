<?php

declare(strict_types=1);

use Quire\Extend;

/*
 * Media: file fields for content (images and PDFs), uploaded in the editor without their metadata, kept
 * while content uses them, and delivered by who may see the content.
 */
return [
    new Extend\Services()
        ->autoload('Quire\\Media\\', __DIR__.'/src'),
];
