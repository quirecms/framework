<?php

declare(strict_types=1);

namespace Quire\Extension\Exception;

/**
 * Enabling or disabling extensions would leave unmet dependencies. The message says it in English, with
 * IDs; the properties are for interfaces that say it in the reader's language, with names.
 *
 * @api
 */
final class DependencyException extends \RuntimeException
{
    /**
     * @param string|null $extension   The ID of the extension that can't be enabled or disabled
     * @param string|null $other       The ID of the one it requires, or that requires it
     * @param string|null $contentType The content type with the field, for {@see DependencyProblem::FieldInUse}
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly ?DependencyProblem $problem = null,
        public readonly ?string $extension = null,
        public readonly ?string $other = null,
        public readonly ?string $contentType = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
