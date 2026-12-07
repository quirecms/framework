<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal\Http;

use Quire\Newsletter\Internal\Subscribers;
use Quire\Newsletter\Internal\Suppression;
use Quire\Newsletter\Internal\Webhook;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "/newsletter/events/postmark": Postmark's webhook. A hard bounce or a spam complaint suppresses the
 * address; the recipient's own unsubscribe at Postmark unsubscribes it. Soft bounces and anything else
 * change nothing. Every accepted request gets the same answer, known address or not.
 *
 * @internal
 */
final readonly class EventsController
{
    public const string ROUTE = 'quire_newsletter_events_postmark';

    /** Postmark's events are a few kilobytes */
    public const int MAX_BYTES = 65_536;

    /** Bounce types that mean the address won't take mail, ever */
    private const array HARD_BOUNCES = ['HardBounce', 'BadEmailAddress'];

    public function __construct(
        private Webhook $webhook,
        private Suppression $suppression,
        private Subscribers $subscribers,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        if (!$this->webhook->accepts(Webhook::POSTMARK, $request->getUser(), $request->getPassword())) {
            return new Response('', Response::HTTP_UNAUTHORIZED, ['WWW-Authenticate' => 'Basic realm="newsletter"']);
        }

        $length = $request->headers->get('Content-Length');
        $body = $request->getContent();

        if ((null !== $length && (int) $length > self::MAX_BYTES) || \strlen($body) > self::MAX_BYTES) {
            return new Response('', Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        try {
            $event = json_decode($body, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new Response('', Response::HTTP_BAD_REQUEST);
        }

        $this->webhook->received(Webhook::POSTMARK);

        if (\is_array($event)) {
            $this->handle($event);
        }

        return new Response('', Response::HTTP_OK);
    }

    /**
     * @param array<mixed> $event
     */
    private function handle(array $event): void
    {
        $email = $event['Email'] ?? $event['Recipient'] ?? null;

        if (!\is_string($email) || '' === $email || mb_strlen($email) > 254) {
            return;
        }

        match (true) {
            'Bounce' === ($event['RecordType'] ?? null) && \in_array($event['Type'] ?? null, self::HARD_BOUNCES, true) => $this->suppression->suppress($email, 'bounce'),
            'SpamComplaint' === ($event['RecordType'] ?? null) => $this->suppression->suppress($email, 'complaint'),
            'SubscriptionChange' === ($event['RecordType'] ?? null) && true === ($event['SuppressSending'] ?? null) => $this->unsubscribe($email),
            default => null,
        };
    }

    private function unsubscribe(string $email): void
    {
        $subscriber = $this->subscribers->byEmail($email);

        if (null !== $subscriber) {
            $this->subscribers->unsubscribe($subscriber['id']);
        }
    }
}
