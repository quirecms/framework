<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal;

use Quire\Clock\Instant;
use Quire\Formatter\Formatter;
use Quire\Http\SiteAddress;
use Quire\Mail\Mail;
use Quire\Mail\Mailer;
use Quire\Newsletter\Internal\Http\UnsubscribeController;

/**
 * An issue as one subscriber's mail: its text in the issue frame, links made absolute at the site's
 * address, and the subscriber's own unsubscribe link, in the body and in the headers mail clients offer.
 * No images from elsewhere, no tracking.
 *
 * @internal
 */
final readonly class IssueMail
{
    /** The formatter profile issues are written in: Markdown, no images, no shortcodes */
    public const string PROFILE = 'newsletter';

    public function __construct(
        private Formatter $formatter,
        private Mailer $mailer,
        private SiteAddress $address,
    ) {
    }

    /**
     * @param array{subject: string, body: string} $issue
     * @param string|null                          $token     The mail's unsubscribe token; null for a test, whose link works for nobody
     * @param string|null                          $confirmed When the address was confirmed
     */
    public function mail(array $issue, string $email, ?string $token, ?string $confirmed): Mail
    {
        $unsubscribe = $this->mailer->link(UnsubscribeController::ROUTE, ['token' => $token ?? 'test']);

        return Mail::to($email)
            ->template('@quire_newsletter/email/issue')
            ->subject('{subject}', ['subject' => $issue['subject']], 'quire-newsletter')
            ->context([
                'subject' => $issue['subject'],
                'html' => $this->html($issue['body']),
                'text' => $issue['body'],
                'address' => $email,
                'confirmed_at' => null === $confirmed ? null : Instant::parse($confirmed),
                'unsubscribe' => $unsubscribe,
                'test' => null === $token,
            ])
            ->bulk($unsubscribe);
    }

    /**
     * The issue's text as HTML, sanitized like content, its links absolute.
     */
    public function html(string $body): string
    {
        $html = $this->formatter->render($body, 'markdown', self::PROFILE);
        $base = rtrim($this->address->configured() ?? '', '/');

        // A mail is read away from the site: "/about" there leads nowhere
        return (string) preg_replace_callback('/\bhref="(\/(?!\/)[^"]*)"/', static fn (array $m): string => 'href="'.$base.$m[1].'"', $html);
    }
}
