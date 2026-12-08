<?php

declare(strict_types=1);

namespace Quire\Newsletter;

/**
 * The newsletter's settings, by key.
 *
 * @api
 *
 * @experimental With quire/newsletter
 */
final class NewsletterSettings
{
    /** Issues are sent to this many subscribers a minute */
    public const string PER_MINUTE = 'quire-newsletter.per_minute';

    private function __construct()
    {
    }
}
