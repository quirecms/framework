<?php

declare(strict_types=1);

namespace Quire\Admin\Site;

/**
 * What an extension says in "Your site right now", added with {@see \Quire\Admin\Extend\Admin::statements()}. It's
 * asked each time the page is opened, so it says what is the case, not what a setting says: whatever decides it on
 * the site decides it here.
 *
 * @internal Until something outside Quire's own packages needs it
 */
interface SiteStatementsInterface
{
    /**
     * Nothing when there's nothing worth saying.
     *
     * @return iterable<SiteStatement>
     */
    public function statements(): iterable;
}
