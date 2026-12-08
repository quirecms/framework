<?php

declare(strict_types=1);

namespace Quire\Mail;

use Quire\Http\SiteAddress;
use Quire\Mail\Internal\Postman;
use Quire\Mail\Internal\Transports;

/**
 * Sends extensions' emails ({@see Mail}): rendered right away, in the email's language, then sent in the
 * background, with retries. Only the finished email waits in the queue, never its templates' variables.
 *
 * @api
 */
final readonly class Mailer
{
    public function __construct(
        private Postman $postman,
        private Transports $transports,
        private SiteAddress $address,
    ) {
    }

    /**
     * @throws MailNotConfiguredException when the site sends no emails, or for bulk email, no bulk email
     * @throws \LogicException            when a template is missing, or the email has no template or subject
     */
    public function send(Mail $mail): void
    {
        if (null === $mail->unsubscribe ? !$this->transports->configured() : !$this->transports->bulkConfigured()) {
            throw new MailNotConfiguredException(null !== $mail->unsubscribe);
        }

        $this->postman->send($mail);
    }

    /**
     * Whether bulk email (see {@see Mail::bulk()}) is sent: the site has a transport for it.
     *
     * @experimental Until a second extension besides quire/newsletter sends bulk email
     */
    public function sendsBulk(): bool
    {
        return $this->transports->bulkConfigured();
    }

    /**
     * An absolute URL for an email: at the site's configured address, never at the host a request named.
     *
     * @param array<string, string|int> $parameters
     *
     * @throws \LogicException when the site's address isn't set
     */
    public function link(string $route, array $parameters = []): string
    {
        return $this->address->generateLink($route, $parameters);
    }
}
