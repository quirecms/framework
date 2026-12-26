<?php

declare(strict_types=1);

namespace Quire\Content\File\Internal;

/**
 * The places that use a file changed while they were being locked: start over.
 *
 * @internal
 */
final class UsesChangedException extends \RuntimeException
{
}
