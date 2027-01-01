<?php

declare(strict_types=1);

namespace Quire\Theme\Exception;

/**
 * Why a theme can't be used, of {@see ThemeException}. Later versions may add cases: say something
 * general for one you don't know.
 *
 * @api
 */
enum ThemeRefusal: string
{
    case NotInstalled = 'not_installed';

    /** It, or a theme it inherits from, inherits from one that isn't installed */
    case ParentNotInstalled = 'parent_not_installed';

    /** It and the themes it inherits from inherit from each other in a circle */
    case Circle = 'circle';

    /** It, or a theme it inherits from, requires an extension that doesn't run */
    case ExtensionNotRunning = 'extension_not_running';

    /** The theme can't be changed at runtime */
    case ReadOnly = 'read_only';
}
