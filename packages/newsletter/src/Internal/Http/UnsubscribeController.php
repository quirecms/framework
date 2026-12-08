<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal\Http;

use Quire\Forms\SubmissionGuard;
use Quire\Newsletter\Internal\Deliveries;
use Quire\Newsletter\Internal\Subscribers;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * An issue's unsubscribe link. Opening it shows a page with one button, and changes nothing. A mail
 * client's one-click unsubscribe (RFC 8058: a POST with "List-Unsubscribe=One-Click") needs no page and
 * no same-origin request. Both are idempotent, and the same link can subscribe the address again.
 *
 * @internal
 */
final readonly class UnsubscribeController
{
    public const string ROUTE = 'quire_newsletter_unsubscribe';

    public function __construct(
        private Deliveries $deliveries,
        private Subscribers $subscribers,
        private Environment $twig,
        private TranslatorInterface $translator,
    ) {
    }

    public function show(string $token): Response
    {
        $subscriber = $this->subscriber($token);

        return null === $subscriber ? $this->render('unknown', $token, Response::HTTP_NOT_FOUND) : $this->render('subscribed' === $subscriber['status'] ? 'ready' : 'unsubscribed', $token);
    }

    public function unsubscribe(Request $request, string $token): Response
    {
        // A mail client's one-click: from wherever it runs, and it reads no page
        if ('One-Click' === $request->request->getString('List-Unsubscribe')) {
            $subscriber = $this->subscriber($token);

            if (null !== $subscriber) {
                $this->subscribers->unsubscribe($subscriber['id']);
            }

            // The same for any token, so none can be tried out
            return SignupController::secure(new Response('', Response::HTTP_OK, ['Content-Type' => 'text/plain; charset=UTF-8']));
        }

        if (!SubmissionGuard::fromTheSite($request)) {
            return SignupController::secure(new Response('Unsubscribing is done from the site\'s own page, or by the mail program.', Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=UTF-8']));
        }

        $subscriber = $this->subscriber($token);

        if (null === $subscriber) {
            return $this->render('unknown', $token, Response::HTTP_NOT_FOUND);
        }

        $this->subscribers->unsubscribe($subscriber['id']);

        return $this->render('unsubscribed', $token);
    }

    public function resubscribe(Request $request, string $token): Response
    {
        if (!SubmissionGuard::fromTheSite($request)) {
            return SignupController::secure(new Response('Subscribing again is done from the site\'s own page.', Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=UTF-8']));
        }

        $subscriber = $this->subscriber($token);

        if (null === $subscriber) {
            return $this->render('unknown', $token, Response::HTTP_NOT_FOUND);
        }

        $this->subscribers->resubscribe($subscriber['id']);

        return $this->render('resubscribed', $token);
    }

    /**
     * @return array{id: string, status: string}|null
     */
    private function subscriber(string $token): ?array
    {
        $id = $this->deliveries->subscriberOf($token);
        $subscriber = null === $id ? null : $this->subscribers->get($id);

        return null === $subscriber ? null : ['id' => $subscriber['id'], 'status' => $subscriber['status']];
    }

    private function render(string $state, string $token, int $status = Response::HTTP_OK): Response
    {
        $headings = [
            'ready' => 'Unsubscribe from the newsletter',
            'unsubscribed' => 'You\'re unsubscribed',
            'resubscribed' => 'You\'re subscribed again',
            'unknown' => 'This address isn\'t on the list',
        ];
        $body = $this->twig->render('@quire_newsletter/unsubscribe.html.twig', ['state' => $state, 'token' => $token]);
        $html = $this->twig->render('@quire_newsletter/page.html.twig', ['heading' => $this->translator->trans($headings[$state], [], 'quire-newsletter'), 'body' => $body]);

        return SignupController::secure(new Response($html, $status));
    }
}
