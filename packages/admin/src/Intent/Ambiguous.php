<?php

declare(strict_types=1);

namespace Quire\Admin\Intent;

/**
 * Words that fit more than one value of a setting: nothing is guessed, the person chooses.
 *
 * @internal
 */
final readonly class Ambiguous
{
    /**
     * @param list<mixed> $values
     */
    public function __construct(public array $values)
    {
    }
}
