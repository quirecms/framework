<?php

declare(strict_types=1);

namespace Quire\Mail;

use Symfony\Component\Mime\Address;

/**
 * An email for {@see Mailer::send()}: to one address, from templates, with a translated subject.
 *
 *     Mail::to($email, $name)
 *         ->template('@acme_forms/email/notify')   // notify.html.twig and notify.txt.twig
 *         ->subject('New message from {name}', ['name' => $name], 'acme-forms')
 *         ->context(['url' => $mailer->link('acme_forms_inbox')])
 *
 * It has no way to set the sender, copies or other headers, on purpose: every email comes from the
 * site's sender ({@see MailSettings::FROM}), so an extension can't send as someone else, and a visitor's
 * address goes in the reply-to.
 *
 * @api
 */
final readonly class Mail
{
    /** Template variables every email has, so the context can't use them */
    public const array RESERVED_CONTEXT = ['email', 'site', 'recipient'];

    /**
     * @param array<string, mixed> $subjectParameters
     * @param array<string, mixed> $context
     */
    private function __construct(
        public Address $recipient,
        public ?string $template = null,
        public string $subject = '',
        public array $subjectParameters = [],
        public ?string $domain = null,
        public array $context = [],
        public ?string $locale = null,
        public ?Address $replyTo = null,
        public ?string $unsubscribe = null,
    ) {
    }

    /**
     * @param string|Address $address An address alone, e.g. "ada@example.com"; a name goes in $name
     *
     * @throws \InvalidArgumentException when it isn't an email address
     */
    public static function to(string|Address $address, ?string $name = null): self
    {
        return new self(self::address($address, $name));
    }

    /**
     * The templates, without their extension: "@acme_forms/email/notify" is notify.html.twig and
     * notify.txt.twig in the extension's namespace. Both are needed. Sites and themes override them like
     * any extension template.
     */
    public function template(string $name): self
    {
        return clone($this, ['template' => $name]);
    }

    /**
     * The subject, translated in the email's locale, e.g. ('New message from {name}', ['name' => …],
     * 'acme-forms').
     *
     * @param array<string, mixed> $parameters
     */
    public function subject(string $text, array $parameters = [], ?string $domain = null): self
    {
        return clone($this, ['subject' => $text, 'subjectParameters' => $parameters, 'domain' => $domain]);
    }

    /**
     * The templates' variables, besides {@see RESERVED_CONTEXT}. They're read when the email is sent, and
     * never kept: only the finished email waits to go out.
     *
     * @param array<string, mixed> $context
     */
    public function context(array $context): self
    {
        return clone($this, ['context' => $context]);
    }

    /**
     * The language of the subject and the templates, e.g. "de". Without one, the site's.
     */
    public function locale(string $locale): self
    {
        return clone($this, ['locale' => $locale]);
    }

    /**
     * Where replies go, e.g. the visitor who wrote to the site's owner.
     *
     * @throws \InvalidArgumentException when it isn't an email address
     */
    public function replyTo(string|Address $address, ?string $name = null): self
    {
        return clone($this, ['replyTo' => self::address($address, $name)]);
    }

    /**
     * Bulk email, e.g. a newsletter's issue: sent through the site's bulk transport (MAILER_BULK_DSN),
     * never its other one, with the headers that let mail clients unsubscribe in one press (RFC 8058:
     * List-Unsubscribe and List-Unsubscribe-Post). These are the only headers an extension can add.
     *
     * @experimental Until a second extension besides quire/newsletter sends bulk email
     *
     * @param string $unsubscribe An absolute URL at the site's address, from {@see Mailer::link()}, that unsubscribes on a POST
     */
    public function bulk(string $unsubscribe): self
    {
        return clone($this, ['unsubscribe' => $unsubscribe]);
    }

    private static function address(string|Address $address, ?string $name): Address
    {
        if ($address instanceof Address) {
            return null === $name ? $address : new Address($address->getAddress(), $name);
        }

        try {
            return new Address($address, $name ?? '');
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException(\sprintf('"%s" isn\'t an email address.', $address), 0, $e);
        }
    }
}
