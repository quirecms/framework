<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Image;

/**
 * An image whose structure can't be read with certainty, so it can't be cleaned and isn't stored.
 *
 * @internal
 */
final class UnreadableImageException extends \RuntimeException
{
}
