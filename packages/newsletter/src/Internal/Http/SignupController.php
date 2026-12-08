<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal\Http;

use Quire\Forms\GuardResult;
use Quire\Forms\SubmissionGuard;
use Quire\Newsletter\Internal\AddressLimits;
use Quire\Newsletter\Internal\Job\SendConfirmation;
use Quire\Newsletter\Internal\SignupForm;
use Quire\Newsletter\Internal\Subscribers;
use Quire\PersonalData\EmailAddress;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * "/newsletter": the signup form on a page of its own, and where every signup form is sent. Every
 * address gets the same answer, on the list or not, and only a pending one gets a mail: the form never
 * tells whether an address is subscribed, and can't be used to mail anyone else.
 *
 * @internal
 */
final readonly class SignupController
{
    public const string ROUTE = 'quire_newsletter';

    public const string SIGNUP_ROUTE = 'quire_newsletter_signup';

    public function __construct(
        private SubmissionGuard $guard,
        private SignupForm $form,
        private Subscribers $subscribers,
        private AddressLimits $limits,
        private MessageBusInterface $bus,
        private Environment $twig,
        private TranslatorInterface $translator,
    ) {
    }

    public function show(): Response
    {
        return $this->page('Get the newsletter', $this->form->render('newsletter-page'));
    }

    public function signUp(Request $request): Response
    {
        $source = $request->request->getString('source');
        $source = 1 === preg_match(SignupForm::SOURCE_PATTERN, $source) ? $source : 'newsletter-page';
        $typed = mb_substr(trim($request->request->getString('email')), 0, 254);

        switch ($this->guard->check($request, SignupForm::NAME, $source)) {
            case GuardResult::NotFromTheSite:
                return self::secure(new Response('Signups are sent from the site\'s own pages.', Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=UTF-8']));
            case GuardResult::TooOften:
                return $this->again($source, $typed, 'This form was sent too often from here. Wait a few minutes, then send it again.', Response::HTTP_TOO_MANY_REQUESTS);
            case GuardResult::Script:
                // It's told it worked, and nothing is kept or sent
                return $this->sent($typed, 'sent');
            case GuardResult::Expired:
                return $this->again($source, $typed, 'The form was open too long, or was sent twice. Check it, then send it again.', Response::HTTP_UNPROCESSABLE_ENTITY);
            case GuardResult::Passed:
                break;
        }

        try {
            $email = EmailAddress::parse($typed)->value;
        } catch (\InvalidArgumentException) {
            return $this->again($source, $typed, 'Enter an email address, e.g. name@example.com.', Response::HTTP_UNPROCESSABLE_ENTITY, 'email');
        }

        // Counted for every address alike, so the answer depends only on how often it was sent
        $limit = $this->limits->take($email);

        if ('limit' === $limit) {
            return $this->page('We can\'t send more emails to this address today', $this->twig->render('@quire_newsletter/limit.html.twig', ['email' => $email]), Response::HTTP_TOO_MANY_REQUESTS);
        }

        if ('ok' === $limit) {
            $id = $this->subscribers->signUp($email, $source, $this->form->wording());

            if (null !== $id) {
                $this->bus->dispatch(new SendConfirmation($id));
            }
        }

        return $this->sent($email, 'ok' === $limit ? 'sent' : 'soon');
    }

    private function sent(string $email, string $state): Response
    {
        return $this->page('Check your inbox', $this->twig->render('@quire_newsletter/sent.html.twig', ['email' => $email, 'state' => $state]));
    }

    private function again(string $source, string $typed, string $message, int $status, string $field = 'form'): Response
    {
        return $this->page('Get the newsletter', $this->form->render($source, $typed, [$field => $this->translator->trans($message, [], 'quire-newsletter')]), $status);
    }

    private function page(string $heading, string $body, int $status = Response::HTTP_OK): Response
    {
        $html = $this->twig->render('@quire_newsletter/page.html.twig', ['heading' => $this->translator->trans($heading, [], 'quire-newsletter'), 'body' => $body]);

        return self::secure(new Response($html, $status));
    }

    public static function secure(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
