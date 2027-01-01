<?php

declare(strict_types=1);

namespace Quire\Extension\Rebuild;

/**
 * Rebuilding the application failed.
 *
 * @api
 */
final class RebuildFailedException extends \RuntimeException
{
    /**
     * @param RebuildOutcome|null $outcome What the site is set to now; null when whoever rebuilt didn't change what is set
     * @param bool                $rebuilt Whether the application was rebuilt for that. When not, it may not work until it is
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly ?RebuildOutcome $outcome = null,
        public readonly bool $rebuilt = false,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
