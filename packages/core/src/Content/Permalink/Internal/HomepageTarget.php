<?php

declare(strict_types=1);

namespace Quire\Content\Permalink\Internal;

use Quire\Content\Content;

/**
 * What the homepage shows now, or why it can't show what it's set to ({@see Homepage}).
 *
 * @internal
 */
final readonly class HomepageTarget
{
    /** The type it should list isn't there, or has no list */
    public const string NO_LIST = 'no_list';

    /** An edition, while its type's whole list has no address */
    public const string NO_ADDRESS = 'no_address';

    /** The page isn't there, or isn't published */
    public const string NO_PAGE = 'no_page';

    /** The route isn't set or isn't there, or is the homepage's own */
    public const string NO_ROUTE = 'no_route';

    /**
     * @param string              $kind    "listing", "edition", "page" or "route"
     * @param self::NO_*|null     $problem Why visitors get the welcome page instead
     * @param string              $reason  The problem in words, for the log
     * @param string              $type    The type a listing or an edition is of
     * @param array<string,mixed> $route   The request attributes of a route
     */
    public function __construct(
        public string $kind,
        public ?string $problem = null,
        public string $reason = '',
        public string $type = '',
        public ?Content $page = null,
        public array $route = [],
    ) {
    }
}
