<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal;

use Quire\Mail\Mailer;
use Quire\Runtime\SiteWarningsInterface;

/**
 * Issues go only through the bulk transport: the site report says when there is none.
 *
 * @internal
 */
final readonly class NewsletterWarnings implements SiteWarningsInterface
{
    public function __construct(
        private Mailer $mailer,
    ) {
    }

    public function warnings(): array
    {
        return $this->mailer->sendsBulk() ? [] : ['The newsletter can\'t send issues: the site has no bulk email transport. Set MAILER_BULK_DSN (on Postmark, its broadcast stream).'];
    }
}
