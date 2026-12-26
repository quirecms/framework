<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Action;

/**
 * An action on the library can't be done; the message says why, in the person's language.
 *
 * @internal
 */
final class ActionRefusedException extends \RuntimeException
{
}
