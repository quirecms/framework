<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Http;

use Psr\Cache\CacheItemPoolInterface;
use Quire\Forms\Internal\FormDefinition;
use Quire\Forms\Internal\FormRenderer;
use Quire\Forms\Internal\Forms;
use Quire\Forms\Internal\FormValidator;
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

        if (!$this->fromTheSite($request)) {
            return $this->secure(new Response('Forms are sent from the site\'s own pages.', Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=UTF-8']));
        }

        $back = $this->back($request->request->getString('back'));

        // The real address behind the site's proxy (trusted proxies), never a header a visitor sets
        if (!$this->limiter->create($name.'|'.($request->getClientIp() ?? 'unknown'))->consume()->isAccepted()) {
            return $this->page($form, $back, [], ['form' => $this->trans('This form was sent too often from here. Wait a few minutes, then send it again.')], Response::HTTP_TOO_MANY_REQUESTS);
        }

        // Filled in by a script: it's told it worked, and nothing is kept or sent
        if ('' !== $request->request->getString(self::HONEYPOT)) {
            return $this->sent($back, $name);
        }

        /** @var array<string, mixed> $posted */
        $posted = $request->request->all('fields');

        if (!$this->tokens->spend($name, $request->request->getString('token'))) {
            return $this->page($form, $back, $posted, ['form' => $this->trans('The form was open too long, or was sent twice. Check it, then send it again.')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        ['values' => $values, 'errors' => $errors, 'subject' => $subject, 'entered' => $entered] = $this->validator->check($form, $posted);

        if ([] !== $errors) {
            return $this->page($form, $back, $entered, $errors, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $id = $this->submissions->store($form, $values, $subject);
        $this->bus->dispatch(new NotifyAboutSubmission($id));

        return $this->sent($back, $name);
    }

    /**
     * The browser says the form came from the site's own page: Sec-Fetch-Site, else Origin. Neither: refused.
     */
    private function fromTheSite(Request $request): bool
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
    private function page(FormDefinition $form, string $back, array $entered, array $errors, int $status): Response
    {
        // Sent again from here, it still goes back to the page it was on
        $html = $this->twig->render('@quire_forms/page.html.twig', ['form' => $form, 'body' => $this->renderer->form($form, $entered, $errors, $back)]);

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
