<?php

declare(strict_types=1);

namespace Quire\PersonalData\Internal;

use Quire\PersonalData\EmailAddress;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Stamps a queued email with fingerprints of its recipients, in a header beside the serialized job, so a
 * person's queued and failed emails are found without unserializing every job.
 *
 * @internal
 */
final readonly class RecipientHeaders implements SerializerInterface
{
    public const string HEADER = 'X-Quire-Recipients';

    public function __construct(
        private SerializerInterface $inner,
        private PersonalDataKey $key,
    ) {
    }

    /**
     * @param array{body: string, headers?: array<string, string>} $encodedEnvelope
     */
    public function decode(array $encodedEnvelope): Envelope
    {
        return $this->inner->decode($encodedEnvelope);
    }

    /**
     * @return array{body: string, headers?: array<string, string>}
     */
    public function encode(Envelope $envelope): array
    {
        $encoded = $this->inner->encode($envelope);
        $message = $envelope->getMessage();

        if (!$message instanceof SendEmailMessage || !$message->getMessage() instanceof Email) {
            return $encoded;
        }

        $email = $message->getMessage();
        $fingerprints = [];

        foreach ([...$email->getTo(), ...$email->getCc(), ...$email->getBcc()] as $address) {
            $fingerprints[] = $this->fingerprint($address);
        }

        $headers = $encoded['headers'] ?? [];
        $headers[self::HEADER] = implode(',', array_filter($fingerprints, static fn (string $f): bool => '' !== $f));
        $encoded['headers'] = $headers;

        return $encoded;
    }

    /**
     * The hex fingerprint of an address, as stored in the header and searched for.
     */
    public function fingerprint(Address|EmailAddress $address): string
    {
        try {
            return bin2hex($this->key->fingerprint($address instanceof EmailAddress ? $address : EmailAddress::parse($address->getAddress())));
        } catch (\LogicException) {
            // Not an address, or no key yet (before the migrations ran): the email is sent without it
            return '';
        }
    }
}
