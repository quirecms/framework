<?php

declare(strict_types=1);

namespace Quire\Content\Permalink;

use Quire\Content\Content;

/**
 * An item without a page of its own has no URL. Check {@see Permalinks::hasPage()} first; in templates,
 * quire_url() returns null for it.
 *
 * @api
 */
final class NoPageException extends \LogicException
{
    public static function for(Content $content): self
    {
        return new self(\sprintf('The %s "%s" has no page of its own, so it has no URL. Check Permalinks::hasPage() first; in templates, quire_url() returns null for it.', $content->type, $content->title));
    }
}
