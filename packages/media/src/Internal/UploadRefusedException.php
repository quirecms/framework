<?php

declare(strict_types=1);

namespace Quire\Media\Internal;

/**
 * Why an upload wasn't stored, as an English message with ICU parameters in the domain "quire-media".
 *
 * @internal
 */
final class UploadRefusedException extends \RuntimeException
{
    /**
     * @param array<string, string|int> $parameters
     */
    public function __construct(string $message, public readonly array $parameters = [])
    {
        parent::__construct($message);
    }
}
