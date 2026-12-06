<?php

declare(strict_types=1);

namespace Quire\PublicUrl;

/**
 * Lists pages of an extension that anyone may see, for the sitemap and whatever else lists the site's
 * pages. Register it with `Extend\PublicUrls::provider()`.
 *
 * It's asked as a visitor who isn't signed in, whoever's request asks: list what such a visitor may
 * open, never a page only some users may. A path that isn't a valid one (see {@see PublicUrl}) is left
 * out and logged.
 *
 * @api
 */
interface PublicUrlProviderInterface
{
    /**
     * @return iterable<PublicUrl>
     */
    public function urls(): iterable;
}
