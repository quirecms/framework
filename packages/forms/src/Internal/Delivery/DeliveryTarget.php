<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Delivery;

use Quire\Storage\StoredObject;

/**
 * A file a form delivers: the item and field it's in, as visitors may see them now.
 *
 * @internal
 */
final readonly class DeliveryTarget
{
    public function __construct(
        public string $contentId,
        public string $field,
        public string $title,
        public string $path,
        public StoredObject $object,
        public string $downloadAs,
    ) {
    }
}
