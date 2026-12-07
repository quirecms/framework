<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Http;

use Psr\Clock\ClockInterface;
use Quire\Clock\Instant;
use Quire\Forms\Internal\Delivery\DeliveryTarget;
use Quire\Forms\Internal\Delivery\DeliveryTargets;
use Quire\Forms\Internal\Delivery\Links;
use Quire\Forms\Internal\Job\SendDownloadLink;
use Quire\Forms\SubmissionGuard;
use Quire\Storage\ObjectStore;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The pages a download link opens. Opening one changes nothing (mail scanners open every link); only its
 * buttons act: download, which spends one of the link's uses and sends the browser to a short-lived URL
 * of the file, and send a new link, once it has expired or been used up.
 *
 * @internal
 */
final readonly class DownloadController
{
    public const string ROUTE = 'quire_forms_download';

    /** How long the file's own URL works, once the button is pressed */
    public const int URL_MINUTES = 10;

    public function __construct(
        private Links $links,
        private DeliveryTargets $targets,
        private ObjectStore $objects,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private Environment $twig,
        private TranslatorInterface $translator,
    ) {
    }

    public function show(string $token): Response
    {
        return $this->page($token, $this->links->find($token));
    }

    public function download(Request $request, string $token): Response
    {
        if (!SubmissionGuard::fromTheSite($request)) {
            return $this->secure(new Response('Downloads are asked for from the site\'s own pages.', Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=UTF-8']));
        }

        $link = $this->links->find($token);
        $target = null === $link ? null : $this->targets->find($link['content_id'], $link['field']);

        // The file is checked before a use is spent; a wrong verifier spends nothing either
        if (!$target instanceof DeliveryTarget || null === $this->links->spend($token)) {
            return $this->page($token, $link);
        }

        $url = $this->objects->temporaryUrl($target->object, $this->clock->now()->modify(\sprintf('+%d minutes', self::URL_MINUTES)), $target->downloadAs);

        return $this->secure(new RedirectResponse($url, Response::HTTP_SEE_OTHER));
    }

    public function renew(Request $request, string $token): Response
    {
        if (!SubmissionGuard::fromTheSite($request)) {
            return $this->secure(new Response('New links are asked for from the site\'s own pages.', Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=UTF-8']));
        }

        $link = $this->links->find($token);
        $target = null === $link ? null : $this->targets->find($link['content_id'], $link['field']);

        if (null === $link || null === $link['subject_email'] || !$target instanceof DeliveryTarget || $this->links->works($link)) {
            return $this->page($token, $link);
        }

        $state = match (true) {
            $this->links->sentToday($link['subject_email']) >= Links::PER_ADDRESS => 'limit',
            $this->links->sentJustNow($link['subject_email'], $link['content_id'], $link['field']) => 'soon',
            default => 'renewed',
        };

        if ('renewed' === $state) {
            $this->bus->dispatch(new SendDownloadLink($this->links->create($link['submission_id'], $link['content_id'], $link['field'])));
        }

        return $this->render($state, $link, $target, 'limit' === $state ? Response::HTTP_TOO_MANY_REQUESTS : Response::HTTP_OK);
    }

    /**
     * @param array{id: string, submission_id: string, selector: string, content_id: string, field: string, created_at: string, expires_at: string, uses: int, max_uses: int, subject_email: ?string}|null $link
     */
    private function page(string $token, ?array $link): Response
    {
        // No such link, or a wrong secret: the same page, so neither can be told apart
        if (null === $link) {
            return $this->render('unknown', null, null, Response::HTTP_NOT_FOUND);
        }

        $target = $this->targets->find($link['content_id'], $link['field']);

        if (!$target instanceof DeliveryTarget) {
            return $this->render('unavailable', $link, null, Response::HTTP_GONE);
        }

        $state = match (true) {
            $this->links->works($link) => 'ready',
            $link['uses'] >= $link['max_uses'] => 'used',
            default => 'expired',
        };

        return $this->render($state, $link, $target, 'ready' === $state ? Response::HTTP_OK : Response::HTTP_GONE, $token);
    }

    /**
     * @param array{id: string, submission_id: string, selector: string, content_id: string, field: string, created_at: string, expires_at: string, uses: int, max_uses: int, subject_email: ?string}|null $link
     */
    private function render(string $state, ?array $link, ?DeliveryTarget $target, int $status, ?string $token = null): Response
    {
        $headings = [
            'ready' => 'Your download is ready',
            'expired' => 'This link has expired',
            'used' => 'This link has been used up',
            'unknown' => 'This link doesn\'t work',
            'unavailable' => 'This file is no longer available',
            'renewed' => 'Check your inbox',
            'soon' => 'Check your inbox',
            'limit' => 'We can\'t send more links to this address today',
        ];
        $body = $this->twig->render('@quire_forms/download.html.twig', [
            'state' => $state,
            'token' => $token,
            'title' => $target?->title,
            'page' => $target?->path,
            'masked' => null === $link || null === $link['subject_email'] ? null : self::mask($link['subject_email']),
            'link' => null === $link ? null : [...$link, 'created_at' => Instant::parse($link['created_at']), 'expires_at' => Instant::parse($link['expires_at'])],
            'remaining' => null === $link ? 0 : $link['max_uses'] - $link['uses'],
        ]);
        $html = $this->twig->render('@quire_forms/page.html.twig', ['heading' => $this->translator->trans($headings[$state], [], 'quire-forms'), 'body' => $body]);

        return $this->secure(new Response($html, $status));
    }

    /**
     * "a•••@example.com": a forwarded link doesn't give the address away.
     */
    public static function mask(string $email): string
    {
        $at = mb_strrpos($email, '@');

        return false === $at || 0 === $at ? '•••' : mb_substr($email, 0, 1).'•••'.mb_substr($email, $at);
    }

    private function secure(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
