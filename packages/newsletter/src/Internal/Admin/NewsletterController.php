<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal\Admin;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Quire\Admin\Security\ConfirmGuard;
use Quire\Audit\AuditLog;
use Quire\Clock\Instant;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Permalink\Permalinks;
use Quire\Mail\Mailer;
use Quire\Mail\MailNotConfiguredException;
use Quire\Newsletter\Internal\IssueMail;
use Quire\Newsletter\Internal\Issues;
use Quire\Permission\Exception\MissingAbilityException;
use Quire\Permission\Internal\AsVisitor;
use Quire\User\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The newsletter in the admin: its subscribers (counts, list, CSV), and its issues, written, previewed,
 * tried on oneself and sent. Seeing addresses and sending to them take an ability admins don't have
 * until they're given it, and exporting or sending takes a fresh sign-in.
 *
 * @internal
 */
final readonly class NewsletterController
{
    public const string ABILITY = 'quire-newsletter.manage';

    public const string ROUTE = 'quire_newsletter_admin';

    public const string CSRF_TOKEN = 'quire_newsletter_admin';

    public const string AUDIT_EXPORTED = 'quire-newsletter.subscribers_exported';

    public const string AUDIT_SENT = 'quire-newsletter.issue_sent';

    private const int PER_PAGE = 100;

    private const array STATUSES = ['subscribed', 'pending', 'unsubscribed'];

    public function __construct(
        private Security $security,
        private Connection $connection,
        private Issues $issues,
        private IssueMail $mails,
        private Mailer $mailer,
        private ContentRepository $content,
        private AsVisitor $asVisitor,
        private Permalinks $permalinks,
        private ConfirmGuard $confirm,
        private CsrfTokenManagerInterface $csrf,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private AuditLog $audit,
        private ClockInterface $clock,
        private Environment $twig,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->assertAllowed();
        $status = \in_array($request->query->getString('status'), self::STATUSES, true) ? $request->query->getString('status') : 'subscribed';
        $page = max(1, $request->query->getInt('page', 1));
        /** @var array<string, int> $counts */
        $counts = array_map(static fn (mixed $count): int => is_numeric($count) ? (int) $count : 0, $this->connection->fetchAllKeyValue('SELECT status, count(*) FROM quire.newsletter_subscriber GROUP BY status'));
        $subscribers = $this->connection->fetchAllAssociative('SELECT email, source, created_at, confirmed_at, unsubscribed_at FROM quire.newsletter_subscriber WHERE status = ? ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?', [$status, self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE]);

        return $this->render('index', [
            'status' => $status,
            'counts' => $counts,
            'subscribers' => array_map(static fn (array $row): array => [
                'email' => $row['email'],
                'source' => $row['source'],
                'created_at' => Instant::parse(\is_string($row['created_at']) ? $row['created_at'] : ''),
                'confirmed_at' => \is_string($row['confirmed_at']) ? Instant::parse($row['confirmed_at']) : null,
                'unsubscribed_at' => \is_string($row['unsubscribed_at']) ? Instant::parse($row['unsubscribed_at']) : null,
            ], \array_slice($subscribers, 0, self::PER_PAGE)),
            'page' => $page,
            'more' => \count($subscribers) > self::PER_PAGE,
            'issues' => $this->issues->all(),
            'bulk' => $this->mailer->sendsBulk(),
        ]);
    }

    public function export(Request $request): Response
    {
        $this->assertAllowed();
        $confirm = $this->confirm->required($request, $this->urls->generate(self::ROUTE));

        if ($confirm instanceof RedirectResponse) {
            return $confirm;
        }

        $this->audit->record(self::AUDIT_EXPORTED, 'newsletter', 'subscribers', 'Newsletter subscribers');
        $rows = $this->connection->iterateAssociative('SELECT email, status, source, wording, created_at, confirmed_at, unsubscribed_at FROM quire.newsletter_subscriber ORDER BY created_at, id');
        $response = new StreamedResponse(static function () use ($rows): void {
            $out = fopen('php://output', 'w');
            \assert(\is_resource($out));
            fputcsv($out, ['email', 'status', 'source', 'wording', 'created_at', 'confirmed_at', 'unsubscribed_at'], escape: '');

            foreach ($rows as $row) {
                fputcsv($out, array_map(self::cell(...), $row), escape: '');
            }

            fclose($out);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', \sprintf('attachment; filename="newsletter-%s.csv"', $this->clock->now()->format('Y-m-d')));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    public function create(Request $request): Response
    {
        $this->assertAllowed();
        $subject = '';
        $body = '';

        // "From an item": a published item's title, summary and link, to start from
        $item = $this->published($request->query->getString('item'));

        if ($item instanceof Content) {
            $subject = $item->title;
            // An item without a page of its own has nothing to link to
            $link = $this->permalinks->hasPage($item) ? '['.$this->translator->trans('Read “{title}”', ['title' => $item->title], 'quire-newsletter').']('.$this->permalinks->url($item).')' : '';
            $body = trim(($item->excerpt ?? '')."\n\n".$link);
        }

        if ($request->isMethod('POST')) {
            $this->assertToken($request);
            $subject = $request->request->getString('subject');
            $body = str_replace("\r\n", "\n", $request->request->getString('body'));

            try {
                $user = $this->security->getUser();
                $id = $this->issues->create($subject, $body, $user instanceof User ? $user->id : null);

                return $this->done($request, 'The draft was saved.', $id);
            } catch (\InvalidArgumentException $e) {
                return $this->render('issue', ['issue' => null, 'subject' => $subject, 'body' => $body, 'error' => $e->getMessage(), 'preview' => null, 'audience' => $this->issues->audience()], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        return $this->render('issue', ['issue' => null, 'subject' => $subject, 'body' => $body, 'error' => null, 'preview' => null, 'audience' => $this->issues->audience()]);
    }

    public function issue(Request $request, string $id): Response
    {
        $this->assertAllowed();
        $issue = $this->issues->get($id) ?? throw new NotFoundHttpException('No such issue.');
        $subject = $issue['subject'];
        $body = $issue['body'];

        if ($request->isMethod('POST')) {
            $this->assertToken($request);
            $subject = $request->request->getString('subject');
            $body = str_replace("\r\n", "\n", $request->request->getString('body'));

            try {
                $this->issues->update($id, $subject, $body);

                return $this->done($request, 'The draft was saved.', $id);
            } catch (\InvalidArgumentException|\LogicException $e) {
                return $this->render('issue', ['issue' => $issue, 'subject' => $subject, 'body' => $body, 'error' => $e->getMessage(), 'preview' => $this->mails->html($issue['body']), 'audience' => $this->issues->audience()], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        return $this->render('issue', ['issue' => $issue, 'subject' => $subject, 'body' => $body, 'error' => null, 'preview' => $this->mails->html($body), 'audience' => $this->issues->audience()]);
    }

    /**
     * Sends the issue to the person signed in, as subscribers will get it, with a link that unsubscribes
     * nobody.
     */
    public function test(Request $request, string $id): RedirectResponse
    {
        $this->assertAllowed();
        $this->assertToken($request);
        $issue = $this->issues->get($id) ?? throw new NotFoundHttpException('No such issue.');
        $user = $this->security->getUser();

        if (!$user instanceof User || null === $user->email) {
            return $this->done($request, 'Your account has no email address to send the test to.', $id, 'error');
        }

        try {
            $this->mailer->send($this->mails->mail($issue, $user->email, null, null));
        } catch (MailNotConfiguredException $e) {
            return $this->done($request, $e->getMessage(), $id, 'error');
        }

        return $this->done($request, 'The test was sent to {email}.', $id, 'success', ['email' => $user->email]);
    }

    public function send(Request $request, string $id): Response
    {
        $this->assertAllowed();
        $issue = $this->issues->get($id) ?? throw new NotFoundHttpException('No such issue.');
        $back = $this->urls->generate(self::ROUTE.'_send', ['id' => $id]);
        $confirm = $this->confirm->required($request, $request->isMethod('POST') ? $back : null);

        if ($confirm instanceof RedirectResponse) {
            return $confirm;
        }

        if (!$request->isMethod('POST')) {
            return $this->render('send', ['issue' => $issue, 'audience' => $this->issues->audience(), 'bulk' => $this->mailer->sendsBulk()]);
        }

        $this->assertToken($request);

        try {
            $recipients = $this->issues->send($id);
        } catch (MailNotConfiguredException|\LogicException $e) {
            return $this->done($request, $e->getMessage(), $id, 'error');
        }

        $this->audit->record(self::AUDIT_SENT, 'newsletter_issue', $id, $issue['subject'], ['recipients' => $recipients]);

        return $this->done($request, '{count, plural, one {The issue is being sent to # subscriber.} other {The issue is being sent to # subscribers.}}', $id, 'success', ['count' => $recipients]);
    }

    /**
     * A CSV cell; one a spreadsheet would read as a formula (=, +, -, @, tab, return) is kept as text.
     */
    private static function cell(mixed $value): string
    {
        $text = \is_scalar($value) ? (string) $value : '';

        return 1 === preg_match('/^[=+\-@\t\r]/', $text) ? "'".$text : $text;
    }

    private function published(string $id): ?Content
    {
        if (1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $id)) {
            return null;
        }

        $item = $this->content->find($id);

        // Only what anyone may read: an issue goes to people who can't see drafts
        return $item instanceof Content ? $this->asVisitor->run(fn (): ?Content => $this->content->query($item->type)->published()->where('id', $id)->first()) : null;
    }

    private function assertAllowed(): void
    {
        if (!$this->security->isGranted(self::ABILITY)) {
            throw MissingAbilityException::of(self::ABILITY, $this->translator->trans('The newsletter takes the right to manage it.', [], 'quire-newsletter'));
        }
    }

    private function assertToken(Request $request): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form expired. Go back, reload the page and try again.');
        }
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function done(Request $request, string $message, string $id, string $type = 'success', array $parameters = []): RedirectResponse
    {
        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);
        $session->getFlashBag()->add($type, $this->translator->trans($message, $parameters, 'quire-newsletter'));

        return new RedirectResponse($this->urls->generate(self::ROUTE.'_issue', ['id' => $id]), Response::HTTP_SEE_OTHER);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(string $template, array $context, int $status = Response::HTTP_OK): Response
    {
        $response = new Response($this->twig->render('@quire_newsletter/admin/'.$template.'.html.twig', $context), $status);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
