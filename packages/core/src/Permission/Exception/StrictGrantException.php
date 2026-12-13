<?php

declare(strict_types=1);

namespace Quire\Permission\Exception;

/**
 * A protected permission wasn't given or taken back, and nothing changed. The message says why; the reason
 * is for what shows it.
 *
 * @internal
 */
final class StrictGrantException extends \RuntimeException
{
    /** The person may not give it out */
    public const string DENIED = 'denied';

    /** The ability, role or person can't have it, or has it already */
    public const string TARGET = 'target';

    public const string NO_CONTACT = 'no_contact';

    public const string NO_MAIL = 'no_mail';

    /** They sign in without one, so there's nothing to ask for */
    public const string NO_PASSWORD = 'no_password';

    public const string WRONG_PASSWORD = 'wrong_password';

    public const string LAST_GIVER = 'last_giver';

    /** The audit log couldn't be written */
    public const string NOT_RECORDED = 'not_recorded';

    /** The emails couldn't be queued */
    public const string NOT_TOLD = 'not_told';

    public function __construct(
        public readonly string $reason,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
