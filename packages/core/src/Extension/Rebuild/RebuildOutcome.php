<?php

declare(strict_types=1);

namespace Quire\Extension\Rebuild;

/**
 * What the site is set to after a change whose rebuild failed, of {@see RebuildFailedException}. Later versions may
 * add cases: say something general for one you don't know.
 *
 * @api
 */
enum RebuildOutcome: string
{
    /** The change was undone: the extensions are disabled again, or the previous theme is set again */
    case PutBack = 'put_back';

    /** The previous theme can't be used any more either: the site uses Quire's built-in templates */
    case BuiltIn = 'built_in';

    /** The change stays, e.g. extensions stay disabled */
    case Kept = 'kept';
}
