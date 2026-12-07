<?php

declare(strict_types=1);

namespace Quire\Schema\Internal;

/**
 * A schema change that can't be applied, with every reason. Nothing was changed.
 *
 * @internal
 */
final class SchemaChangeRefusedException extends \RuntimeException
{
    /**
     * @param list<string> $problems
     */
    public function __construct(
        public readonly array $problems,
        ?\Throwable $previous = null,
    ) {
        parent::__construct('The schema change can\'t be applied: '.implode(' ', $problems), 0, $previous);
    }
}
