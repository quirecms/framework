<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

/**
 * What adding the images of items to the library did.
 *
 * @internal
 */
final readonly class AddedImages
{
    /**
     * @param bool $more Whether others are still only on their items: too many for one go
     */
    public function __construct(
        public int $added,
        public bool $more,
    ) {
    }
}
