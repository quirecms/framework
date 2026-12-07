<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Http;

use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Quire\Forms\Internal\Delivery\DeliveryTargets;
use Quire\Forms\Internal\Delivery\Links;
use Quire\Forms\Internal\Delivery\ReplyTo;
use Quire\Forms\Internal\FormDefinition;
use Quire\Forms\Internal\FormRenderer;
use Quire\Forms\Internal\Forms;
use Quire\Forms\Internal\FormValidator;
use Quire\Forms\Internal\Job\SendDownloadLink;
use Quire\Forms\Internal\RenderToken;
use Quire\Forms\Internal\Submissions;
use Quire\Forms\Job\NotifyAboutSubmission;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * POST /forms/{name}: a visitor sends a form.
 *
 * Without a session (a page with a form sets no cookie), what's sent is taken only when it comes from the
 * site's own page (the browser's Sec-Fetch-Site or Origin), with the token the form was rendered with (not
 * too soon, not too late, once), within the rate limit per form and address, and without the hidden field
 * people don't see filled in. Its values are then checked, kept, and mailed in the background.
 *
 * @internal
 */
final readonly class SubmitController
{
    public const string ROUTE = 'quire_forms_submit';

    /** The field people don't see and scripts fill in */
    public const string HONEYPOT = 'website';

    /** Submissions per form and address */
    public const int LIMIT = 5;

    private RateLimiterFactory $limiter;

    public function __construct(
        private Forms $forms,
        private FormValidator $validator,
        private RenderToken $tokens,
        private Submissions $submissions,
        private DeliveryTargets $targets,
        private Links $links,
        private ReplyTo $replyTo,
        private Connection $connection,
        private FormRenderer $renderer,
        private MessageBusInterface $bus,
        private Environment $twig,
        private TranslatorInterface $translator,
        #[Autowire(service: 'cache.app')]
        CacheItemPoolInterface $cache,
    ) {
        $this->limiter = new RateLimiterFactory(['id' => 'quire_forms_submit', 'policy' => 'sliding_window', 'limit' => self::LIMIT, 'interval' => '15 minutes'], new CacheStorage($cache));
    }

    public function __invoke(Request $request, string $name): Response
    {
        $form = $this->forms->get($name) ?? throw new NotFoundHttpException('No such form.');

        if (!self::fromTheSite($request)) {
            return $this->secure(new Response('Forms are sent from the site\'s own pages.', Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=UTF-8']));
        }

        $back = $this->back($request->request->getString('back'));

        // The real address behind the site's proxy (trusted proxies), never a header a visitor sets
        if (!$this->limiter->create($name.'|'.($request->getClientIp() ?? 'unknown'))->consume()->isAccepted()) {
            return $this->page($form, $back, [], ['form' => $this->trans('This form was sent too often from here. Wait a few minutes, then send it again.')], Response::HTTP_TOO_MANY_REQUESTS);
        }

        /** @var array<string, mixed> $posted */
        $posted = $request->request->all('fields');
        // The file a delivering form is for: signed by its token, so it can't be swapped
        $target = null !== $form->delivers ? $request->request->getString('target') : '';
        $typed = $this->typedAddress($form, $posted);

        // Filled in by a script: it's told it worked, and nothing is kept or sent
        if ('' !== $request->request->getString(self::HONEYPOT)) {
            return null !== $form->delivers ? $this->delivered($form, $back, $target, $typed, 'sent') : $this->sent($back, $name);
        }

        if (!$this->tokens->spend($name, $request->request->getString('token'), $target)) {
            return $this->page($form, $back, $posted, ['form' => $this->trans('The form was open too long, or was sent twice. Check it, then send it again.')], Response::HTTP_UNPROCESSABLE_ENTITY, $target);
        }

        ['values' => $values, 'errors' => $errors, 'subject' => $subject, 'entered' => $entered] = $this->validator->check($form, $posted);

        if ([] !== $errors) {
            return $this->page($form, $back, $entered, $errors, Response::HTTP_UNPROCESSABLE_ENTITY, $target);
        }

        if (null !== $form->delivers) {
            return $this->deliver($form, $back, $target, $values, $subject, $typed, $entered);
        }

        $id = $this->submissions->store($form, $values, $subject);
        $this->bus->dispatch(new NotifyAboutSubmission($id));

        return $this->sent($back, $name);
    }

    /**
     * A link to the file, mailed to the subject's address, within what one address may get in a day.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $entered
     */
    private function deliver(FormDefinition $form, string $back, string $target, array $values, ?string $subject, string $typed, array $entered): Response
    {
        \assert(null !== $form->delivers);
        $contentId = $target;
        $field = $form->delivers['field'];

        if (!$this->targets->find($contentId, $field, $form->delivers['type']) instanceof \Quire\Forms\Internal\Delivery\DeliveryTarget || null === $this->replyTo->address($form->notify)) {
            return $this->secure(new Response($this->twig->render('@quire_forms/page.html.twig', ['heading' => $form->label, 'body' => '<p>'.htmlspecialchars($this->trans('This file is no longer available.')).'</p>']), Response::HTTP_GONE));
        }

        if (null === $subject) {
            return $this->page($form, $back, $entered, ['form' => $this->trans('Enter the email address the link goes to.')], Response::HTTP_UNPROCESSABLE_ENTITY, $target);
        }

        if ($this->links->sentToday($subject) >= Links::PER_ADDRESS) {
            return $this->page($form, $back, $entered, ['form' => $this->trans('We can’t send more links to this address today. To protect inboxes from abuse, one address gets a few links a day. Use the link in an earlier email, or try again tomorrow.')], Response::HTTP_TOO_MANY_REQUESTS, $target);
        }

        if ($this->links->sentJustNow($subject, $contentId, $field)) {
            return $this->delivered($form, $back, $target, $typed, 'soon');
        }

        $link = $this->connection->transactional(fn (): string => $this->links->create($this->submissions->store($form, $values, $subject), $contentId, $field));
        $this->bus->dispatch(new SendDownloadLink($link));

        return $this->delivered($form, $back, $target, $typed, 'sent');
    }

    /**
     * "Check your inbox", the same for every address, and for a script that filled in the hidden field:
     * nothing tells whether an address asked before. It can send the form again.
     */
    private function delivered(FormDefinition $form, string $back, string $target, string $typed, string $state): Response
    {
        $body = $this->twig->render('@quire_forms/delivered.html.twig', [
            'form' => $form,
            'email' => $typed,
            'state' => $state,
            'again' => $this->renderer->again($form, $typed, $back, $target),
        ]);

        return $this->secure(new Response($this->twig->render('@quire_forms/page.html.twig', ['form' => $form, 'heading' => $this->trans('Check your inbox'), 'body' => $body])));
    }

    /**
     * The subject's address as it was typed, to show it back.
     *
     * @param array<string, mixed> $posted
     */
    private function typedAddress(FormDefinition $form, array $posted): string
    {
        $name = $form->subject()?->name();
        $value = null === $name ? null : ($posted[$name] ?? null);

        return \is_string($value) ? mb_substr(trim($value), 0, 254) : '';
    }

    /**
     * The browser says the form came from the site's own page: Sec-Fetch-Site, else Origin. Neither: refused.
     */
    public static function fromTheSite(Request $request): bool
    {
        $site = $request->headers->get('Sec-Fetch-Site');

        if (null !== $site) {
            return 'same-origin' === $site;
        }

        $origin = $request->headers->get('Origin');

        return null !== $origin && $origin === $request->getSchemeAndHttpHost();
    }

    /**
     * The page the form was on: a path of this site, else the homepage.
     */
    private function back(string $path): string
    {
        return 1 === preg_match('~^/(?![/\\\\])[^\s\x00-\x1F\x7F?#]{0,1999}$~D', $path) ? $path : '/';
    }

    private function sent(string $back, string $name): RedirectResponse
    {
        return $this->secure(new RedirectResponse($back.'?'.http_build_query([FormRenderer::SENT => $name]).'#form-'.$name, Response::HTTP_SEE_OTHER));
    }

    /**
     * @param array<string, mixed>  $entered
     * @param array<string, string> $errors
     */
    private function page(FormDefinition $form, string $back, array $entered, array $errors, int $status, string $target = ''): Response
    {
        // Sent again from here, it still goes back to the page it was on
        $html = $this->twig->render('@quire_forms/page.html.twig', ['form' => $form, 'body' => $this->renderer->form($form, $entered, $errors, $back, '' === $target ? null : $target)]);

        return $this->secure(new Response($html, $status));
    }

    /**
     * @template T of Response
     *
     * @param T $response
     *
     * @return T
     */
    private function secure(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }

    private function trans(string $message): string
    {
        return $this->translator->trans($message, [], 'quire-forms');
    }
}
