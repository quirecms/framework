<?php

declare(strict_types=1);

namespace Quire\Content\Permalink;

use Quire\Content\Content;

/**
 * The URLs of a content type whose pages its extension serves through its own routes, for URLs a permalink
 * pattern can't express, e.g. docs by product and version (`/products/acme/docs/1.2.0/install`). Registered with
 * {@see \Quire\Extend\ContentType::urls()}; {@see Permalinks} asks it, so quire_url(), the sitemap, feeds,
 * search results and the admin's links lead to those pages.
 *
 * The routes that serve the pages answer 404 for any path this doesn't return, and mark the item they show
 * as the request's content ({@see \Quire\Theme\Navigation\Navigation::CONTENT_ATTRIBUTE}). Prove both with
 * {@see \Quire\Testing\ContentUrlsContract}.
 *
 * @experimental Until a second extension uses it
 */
interface ContentUrlsInterface
{
    /**
     * The item's path relative to where Quire is mounted, starting with "/", e.g. "/products/acme/docs/1.2.0".
     * It's asked for every item of a sitemap, feed or search result: read the item's own fields, never the
     * database, or load what's shared once per request.
     */
    public function path(Content $item): string;
}
