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
    /**
     * @param bool $bulk For bulk email, which goes only through its own transport
     */
    public function __construct(bool $bulk = false)
    {
        parent::__construct($bulk
            ? 'The site sends no bulk email: set its bulk transport (MAILER_BULK_DSN). Bulk email never goes through the main one.'
            : 'The site sends no emails: set its mail server ("framework.mailer.dsn", usually MAILER_DSN).');
    }
}
