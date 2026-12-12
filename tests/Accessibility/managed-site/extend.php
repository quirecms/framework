<?php

declare(strict_types=1);

use Quire\Content\Type\Capability;

/*
 * The CI's site with a content type only its own code writes, as a sync would (src/Ci), to check the
 * admin's read-only view of its items.
 */
return [
    new Quire\Extend\Assets()->entrypoint('app'),

    new Quire\Extend\ContentType('synced_doc')
        ->label('Synced doc', 'Synced docs')
        ->capabilities(Capability::LISTABLE, Capability::EXCERPT)
        ->permalink('/synced/{slug}')
        ->field('version', 'string', label: 'Version')
        ->field('path', 'string', filterable: true, label: 'Path')
        ->field('latest', 'bool', filterable: true, label: 'Latest')
        ->versionedBy('version', of: ['path'], newest: 'latest')
        ->field('html_url', 'string', label: 'Address upstream')
        ->managed(source: 'Upstream', link: 'html_url'),
];
