<?php

declare(strict_types=1);

namespace Quire\Fixtures\Pageless;

use Quire\Content\Content;
use Quire\Content\Permalink\ContentUrlsInterface;

/**
 * A manual's page is /manuals/{product}/{path}, from its own fields: no query.
 */
final class ManualUrls implements ContentUrlsInterface
{
    public function path(Content $item): string
    {
        return '/manuals/'.self::text($item->field('product')).'/'.self::text($item->field('path'));
    }

    /**
     * A manual marked as an older edition isn't listed.
     */
    public function listed(Content $item): bool
    {
        return true !== $item->field('older');
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }
}
