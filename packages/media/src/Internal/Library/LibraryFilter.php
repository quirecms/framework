<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

/**
 * Which files of the library a list shows.
 *
 * @internal
 */
enum LibraryFilter: string
{
    case All = 'all';
    case Images = 'images';
    case Pdfs = 'pdfs';
    /** Nothing uses them: no field, no changes that wait, and no text has their address */
    case Unused = 'unused';
    /** Deleted, and not gone yet: for those who manage the library */
    case Trash = 'trash';
}
