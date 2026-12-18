<?php

declare(strict_types=1);

namespace Quire\Admin\Site\Menu;

/**
 * A change the menu can't take: the reason is one of the constants, for the editor to say it in the
 * person's language, about the entry of that ID.
 *
 * @internal
 */
final class MenuEditRefusedException extends \RuntimeException
{
    /** Not in the menu (any more) */
    public const string GONE = 'gone';

    /** First among those beside it: it can't move up */
    public const string FIRST = 'first';

    /** First among those beside it: there's no entry above to go under */
    public const string FIRST_UNDER = 'first_under';

    /** Last among those beside it: it can't move down */
    public const string LAST = 'last';

    /** At the top level: it can't move out */
    public const string TOP = 'top';

    /** It would go deeper than the theme draws the menu */
    public const string TOO_DEEP = 'too_deep';

    public function __construct(
        public readonly string $reason,
        public readonly string $id,
    ) {
        parent::__construct(\sprintf('The entry "%s" can\'t change that way (%s).', $id, $reason));
    }
}
