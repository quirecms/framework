<?php

declare(strict_types=1);

namespace Quire\Theme\Navigation\Menu;

/**
 * A menu that can't be stored, e.g. a link that isn't one, or deeper than the theme draws. The message says
 * what to change.
 *
 * @api
 */
final class InvalidMenuException extends \InvalidArgumentException
{
}
