<?php

declare(strict_types=1);

namespace Quire\Mail;

/**
 * The settings of the site's emails.
 *
 * @api
 */
final class MailSettings
{
    /**
     * Who every email comes from, e.g. "Tournament news <news@example.com>". Empty: the site's title and
     * noreply@ the site's domain. Extensions can't choose another sender (see {@see Mail}).
     */
    public const string FROM = 'quire.mail.from';
}
