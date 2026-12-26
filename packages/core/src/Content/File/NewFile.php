<?php

declare(strict_types=1);

namespace Quire\Content\File;

use Quire\Storage\StoredObject;

/**
 * The stored file that takes another's place, with what its values say about it.
 *
 * @experimental
 */
final readonly class NewFile
{
    /**
     * @param int|null $width  An image's, in pixels
     * @param int|null $height An image's, in pixels
     */
    public function __construct(
        public StoredObject $object,
        public string $name,
        public ?int $width = null,
        public ?int $height = null,
    ) {
    }
}
