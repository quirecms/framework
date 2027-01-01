<?php

declare(strict_types=1);

namespace Quire\Theme\Exception;

/**
 * A theme can't be used. The message says why and what to do, in English and with IDs; the properties are
 * for interfaces that say it in the reader's language, with names.
 *
 * @api
 */
final class ThemeException extends \RuntimeException
{
    /**
     * @param string|null $theme The ID of the theme it's about: the one asked for, or one it inherits from
     * @param string|null $needs The ID of the theme or extension that one needs
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly ?ThemeRefusal $refusal = null,
        public readonly ?string $theme = null,
        public readonly ?string $needs = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
