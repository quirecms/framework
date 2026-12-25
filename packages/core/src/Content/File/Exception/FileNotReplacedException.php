<?php

declare(strict_types=1);

namespace Quire\Content\File\Exception;

use Quire\Content\File\ReplaceObstacle;

/**
 * The file wasn't replaced anywhere, because it can't be in some places.
 *
 * @experimental
 */
final class FileNotReplacedException extends \RuntimeException
{
    /**
     * @param list<ReplaceObstacle> $obstacles Empty when it's used in too many places
     */
    public function __construct(
        public readonly array $obstacles,
        string $message = 'The file can\'t be replaced everywhere it\'s used, so nothing was changed.',
    ) {
        parent::__construct($message);
    }
}
