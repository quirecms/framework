<?php

declare(strict_types=1);

namespace Quire\Mail\Internal;

use Quire\Http\SiteAddress;
use Quire\Mail\Mail;
use Quire\Mail\MailSettings;
use Quire\Settings\Settings;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\BodyRendererInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Renders an email now, in its language, and hands the finished email to Symfony's mailer, which
 * queues it. Symfony would otherwise queue the templates' names and variables and render them in the
 * worker: in the worker's language, with a template error showing only there, and with the variables'
 * objects stored until then.
 *
 * @internal
 */
final readonly class Postman
{
    public function __construct(
        private Settings $settings,
        private SiteAddress $address,
        private TranslatorInterface $translator,
        private Environment $twig,
        #[Autowire(service: 'twig.mime_body_renderer')]
        private BodyRendererInterface $renderer,
        private ?MailerInterface $mailer = null,
    ) {
    }

    /**
     * Sends whether or not a transport that sends is set: with "null://", the email is dropped.
     *
     * @throws \LogicException when there's no mailer, a template is missing, or the email has no template or subject
     */
    public function send(Mail $mail): void
    {
        if (!$this->mailer instanceof MailerInterface) {
            throw new \LogicException('Sending emails needs Symfony Mailer: set "framework.mailer.dsn".');
        }

        $template = $mail->template ?? throw new \LogicException('The email has no template: set one with template().');

        if ('' === $mail->subject) {
            throw new \LogicException('The email has no subject: set one with subject().');
        }

        foreach (['html', 'txt'] as $part) {
            if (!$this->twig->getLoader()->exists(\sprintf('%s.%s.twig', $template, $part))) {
                throw new \LogicException(\sprintf('The email template "%s.%s.twig" doesn\'t exist. An email has both an HTML part (.html.twig) and a text part (.txt.twig).', $template, $part));
            }
        }

        $reserved = array_values(array_intersect(array_keys($mail->context), Mail::RESERVED_CONTEXT));

        if ([] !== $reserved) {
            throw new \LogicException(\sprintf('The email\'s context can\'t use "%s": every email has %s.', implode('", "', $reserved), '"'.implode('", "', Mail::RESERVED_CONTEXT).'"'));
        }

        $locale = $mail->locale ?? $this->settings->getString('site.locale');
        $email = new TemplatedEmail()
            ->to($mail->recipient)
            ->from($this->sender())
            ->subject($this->translator->trans($mail->subject, $mail->subjectParameters, $mail->domain, $locale))
            ->htmlTemplate($template.'.html.twig')
            ->textTemplate($template.'.txt.twig')
            ->context([...$mail->context, 'recipient' => ['address' => $mail->recipient->getAddress(), 'name' => $mail->recipient->getName()]])
            ->locale($locale);

        if ($mail->replyTo instanceof Address) {
            $email->replyTo($mail->replyTo);
        }

        if (null !== $mail->unsubscribe) {
            $this->bulk($email, $mail->unsubscribe);
        }

        // Rendering drops the templates' names and variables (markAsRendered()), so only the finished
        // email is queued; it's rendered in its locale (the renderer switches to it).
        $this->renderer->render($email);
        $this->mailer->send($email);
    }

    /**
     * Bulk email's headers: RFC 8058's two, for one URL at the site's own address, and the transport.
     */
    private function bulk(TemplatedEmail $email, string $unsubscribe): void
    {
        // The configured address only: a worker's router would otherwise name whatever default it has
        $configured = $this->address->configured();

        if (null === $configured) {
            throw new \LogicException('Bulk email needs the site\'s address (DEFAULT_URI): its unsubscribe links must name it.');
        }

        $site = parse_url($configured, \PHP_URL_HOST);
        $url = parse_url($unsubscribe);

        // HTTPS only: RFC 8058 requires it of one-click unsubscribe, and mail providers ignore it otherwise
        if (1 === preg_match('/[\x00-\x20<>"]/', $unsubscribe) || false === $url || 'https' !== ($url['scheme'] ?? null) || !\is_string($site) || ($url['host'] ?? null) !== $site) {
            throw new \LogicException(\sprintf('A bulk email\'s unsubscribe URL is an https URL at the site\'s address, from Mailer::link(), not "%s".', $unsubscribe));
        }

        $email->getHeaders()
            ->addTextHeader('List-Unsubscribe', '<'.$unsubscribe.'>')
            ->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click')
            // Symfony's mailer sends it through this transport, and removes the header
            ->addTextHeader('X-Transport', Transports::BULK);
    }

    /**
     * Who emails come from: the setting "quire.mail.from", or "<site title> <noreply@the site's domain>": the configured
     * address's, else the request's when the application trusts only its own hosts, else localhost (quire:about warns).
     */
    public function sender(): Address
    {
        $from = $this->settings->get(MailSettings::FROM);

        if (\is_string($from) && '' !== $from) {
            return Address::create($from);
        }

        $host = parse_url($this->address->configured() ?? $this->link(), \PHP_URL_HOST);

        return new Address('noreply@'.(\is_string($host) ? preg_replace('/^www\./', '', $host) : 'localhost'), $this->settings->getString('site.title'));
    }

    private function link(): string
    {
        try {
            return $this->address->generateLink('quire_home');
        } catch (\LogicException) {
            return '';
        }
    }
}
