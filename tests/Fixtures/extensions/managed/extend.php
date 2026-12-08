<?php

declare(strict_types=1);

use Quire\Content\Type\Capability;
use Quire\Extend;

/*
 * A test extension whose content type only its own code writes, as a sync would: "synced_doc".
 */
return [
    new Extend\ContentType('synced_doc')
        ->label('Synced doc', 'Synced docs')
        ->capabilities(Capability::LISTABLE, Capability::SEARCHABLE, Capability::REVISIONS, Capability::SCHEDULING)
        ->permalink('/synced/{slug}')
        ->field('version', 'string', filterable: true, label: 'Version')
        ->managed(),
];
