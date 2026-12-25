<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

/**
 * Why something can't be done with the library: a message to translate, in the domain "quire-media".
 *
 * @internal
 */
final class LibraryRefusedException extends \RuntimeException
{
    /**
     * @param array<string, string|int> $parameters
     */
    public function __construct(
        string $message,
        public readonly array $parameters = [],
    ) {
        parent::__construct($message);
    }
}
