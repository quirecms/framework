<?php

declare(strict_types=1);

namespace Quire\Mail;

/**
 * The site sends no emails: no mail transport is set, or only "null://", which drops them. Catch it to
 * offer another way, e.g. a mailto: link.
 *
 * @api
 */
final class MailNotConfiguredException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('The site sends no emails: set its mail server ("framework.mailer.dsn", usually MAILER_DSN).');
    }
}
