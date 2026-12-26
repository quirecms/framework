<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

use Quire\Content\File\FileUse;

/**
 * The file can't be deleted: content uses it.
 *
 * @internal
 */
final class FileInUseException extends \RuntimeException
{
    /**
     * @param non-empty-list<FileUse> $uses
     */
    public function __construct(
        public readonly LibraryFile $inUse,
        public readonly array $uses,
    ) {
        parent::__construct('The file is in use.');
    }
}
