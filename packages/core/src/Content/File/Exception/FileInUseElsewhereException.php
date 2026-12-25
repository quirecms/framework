<?php

declare(strict_types=1);

namespace Quire\Content\File\Exception;

/**
 * Others were changing the places that use the file at the same moment, twice in a row. Nothing was
 * changed, and trying again usually works.
 *
 * @experimental
 */
final class FileInUseElsewhereException extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Something else is changing the items that use this file. Try again.', previous: $previous);
    }
}
