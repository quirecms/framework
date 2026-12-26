<?php

declare(strict_types=1);

namespace Quire\Content\File;

/**
 * Why a file can't be replaced in one of the places that use it.
 *
 * @experimental
 */
final readonly class ReplaceObstacle
{
    /** The person may not change the item, or not what visitors see of it */
    public const string ACCESS = 'access';

    /** The field doesn't take the new file, or its type can't replace files */
    public const string FIELD = 'field';

    /** The item is kept by an extension, or its changes need approval */
    public const string LOCKED = 'locked';

    /** The item would break a rule or fail a content check */
    public const string INVALID = 'invalid';

    /** A text has the old file's address in it */
    public const string ADDRESS = 'address';

    /**
     * @param self::* $kind
     */
    public function __construct(
        public string $kind,
        public string $contentId,
        public string $property,
        public string $message,
    ) {
    }
}
