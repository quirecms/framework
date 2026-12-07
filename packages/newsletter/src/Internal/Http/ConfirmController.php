<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal\Http;

use Quire\Clock\Instant;
use Quire\Forms\SubmissionGuard;
use Quire\Newsletter\Internal\AddressLimits;
use Quire\Newsletter\Internal\Job\SendConfirmation;
use Quire\Newsletter\Internal\Subscribers;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * A confirm link's pages. Opening one changes nothing (mail scanners open every link); its button
 * subscribes. An expired link can ask for a new one.
 *
 * @internal
 */
final readonly class ConfirmController
{
    public const string ROUTE = 'quire_newsletter_confirm';

    public function __construct(
        private Subscribers $subscribers,
        private AddressLimits $limits,
        private MessageBusInterface $bus,
        private Environment $twig,
        private TranslatorInterface $translator,
    ) {
    }

    public function show(string $token): Response
    {
        return $this->page($token);
    }

    public function confirm(Request $request, string $token): Response
    {
        if (!SubmissionGuard::fromTheSite($request)) {
            return SignupController::secure(new Response('Subscriptions are confirmed from the site\'s own pages.', Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=UTF-8']));
        }

        return $this->subscribers->confirm($token) ? $this->render('confirmed', null) : $this->page($token);
    }

    public function renew(Request $request, string $token): Response
    {
        if (!SubmissionGuard::fromTheSite($request)) {
            return SignupController::secure(new Response('New links are asked for from the site\'s own pages.', Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=UTF-8']));
        }

        $link = $this->subscribers->find($token);

        if (null === $link || $link['works'] || 'pending' !== $link['subscriber']['status']) {
            return $this->page($token);
        }

        $state = match ($this->limits->take($link['subscriber']['email'])) {
            'ok' => 'renewed',
            'soon' => 'soon',
            'limit' => 'limit',
        };

        if ('renewed' === $state) {
            $this->bus->dispatch(new SendConfirmation($link['subscriber']['id']));
        }

        return $this->render($state, $link['subscriber']['email'], 'limit' === $state ? Response::HTTP_TOO_MANY_REQUESTS : Response::HTTP_OK);
    }

    private function page(string $token): Response
    {
        // No such link, or a wrong secret: the same page, so neither can be told apart
        $link = $this->subscribers->find($token);

        if (null === $link || 'unsubscribed' === $link['subscriber']['status']) {
            return $this->render('unknown', null, Response::HTTP_NOT_FOUND);
        }

        if ('subscribed' === $link['subscriber']['status']) {
            return $this->render('subscribed', null);
        }

        return $link['works']
            ? $this->render('ready', $link['subscriber']['email'], Response::HTTP_OK, $token, Instant::parse($link['expires_at']))
            : $this->render('expired', $link['subscriber']['email'], Response::HTTP_GONE, $token);
    }

    private function render(string $state, ?string $email, int $status = Response::HTTP_OK, ?string $token = null, ?\DateTimeImmutable $expires = null): Response
    {
        $headings = [
            'ready' => 'Confirm your subscription',
            'confirmed' => 'You\'re subscribed',
            'subscribed' => 'You\'re subscribed',
            'expired' => 'This link has expired',
            'unknown' => 'This link doesn\'t work',
            'renewed' => 'Check your inbox',
            'soon' => 'Check your inbox',
            'limit' => 'We can\'t send more emails to this address today',
        ];
        $body = $this->twig->render('@quire_newsletter/confirm.html.twig', [
            'state' => $state,
            'token' => $token,
            'masked' => null === $email ? null : $this->mask($email),
            'expires_at' => $expires,
        ]);
        $html = $this->twig->render('@quire_newsletter/page.html.twig', ['heading' => $this->translator->trans($headings[$state], [], 'quire-newsletter'), 'body' => $body]);

        return SignupController::secure(new Response($html, $status));
    }

    /**
     * "a•••@example.com": a forwarded link doesn't give the address away.
     */
    private function mask(string $email): string
    {
        $at = mb_strrpos($email, '@');

        return false === $at || 0 === $at ? '•••' : mb_substr($email, 0, 1).'•••'.mb_substr($email, $at);
    }
}
