<?php

declare(strict_types=1);

namespace Quire\Permission\Exception;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * A 403 that says what it takes: any one of its abilities. The admin's refusal page names them and who can
 * give them; elsewhere it's a 403 like any other. The message is for people, in their language.
 *
 *     throw MissingAbilityException::of('quire.settings.manage', 'Changing the site\'s settings takes the right to do so.');
 *
 * @api
 */
final class MissingAbilityException extends AccessDeniedHttpException
{
    /**
     * @param non-empty-list<string> $abilities Any one of them would do
     */
    public function __construct(
        private readonly array $abilities,
        string $message = '',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $previous);
    }

    public static function of(string $ability, string $message = '', ?\Throwable $previous = null): self
    {
        return new self([$ability], $message, $previous);
    }

    /**
     * @return non-empty-list<string>
     */
    public function abilities(): array
    {
        return $this->abilities;
    }
}
