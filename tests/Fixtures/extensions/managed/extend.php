<?php

declare(strict_types=1);

use Quire\Content\Type\Capability;
use Quire\Extend;

/*
 * A test extension whose content types only its own code writes, as a sync would: "synced_doc", and "manual",
 * whose items are versions of one another: a manual of each release.
 */
return [
    new Extend\ContentType('synced_doc')
        ->label('Synced doc', 'Synced docs')
        ->capabilities(Capability::LISTABLE, Capability::SEARCHABLE, Capability::REVISIONS, Capability::SCHEDULING)
        ->permalink('/synced/{slug}')
        ->field('version', 'string', filterable: true, label: 'Version')
        ->field('html_url', 'string', label: 'Address upstream')
        ->field('platforms', 'json', label: 'Platforms')
        ->field('files', 'json', label: 'Files')
        // Shown by another extension's widget (quire-fixture-hello's), which a read-only view leaves out
        ->field('shade', 'string', label: 'Shade', widget: 'color')
        ->managed(source: 'Upstream', link: 'html_url'),

    new Extend\ContentType('manual')
        ->label('Manual', 'Manuals')
        ->capabilities(Capability::SEARCHABLE)
        ->field('tool', 'relation', options: ['types' => ['page', 'synced_doc'], 'multiple' => false], label: 'Tool')
        ->field('path', 'string', filterable: true, label: 'Path')
        ->field('release', 'string', label: 'Release')
        ->field('latest', 'bool', filterable: true, label: 'Latest')
        ->versionedBy('release', of: ['tool', 'path'], newest: 'latest')
        ->managed(source: 'Upstream'),
];
