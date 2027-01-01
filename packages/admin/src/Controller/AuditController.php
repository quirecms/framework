<?php

declare(strict_types=1);

namespace Quire\Admin\Controller;

use Psr\Clock\ClockInterface;
use Quire\Action\Exception\ActionDeniedException;
use Quire\Action\Exception\InvalidArgumentsException;
use Quire\Admin\Audit\AuditEntries;
use Quire\Admin\Site\LoweringQuestion;
use Quire\Audit\AuditEntry;
use Quire\Audit\AuditLog;
use Quire\Audit\AuditQuery;
use Quire\Audit\AuditUndo;
use Quire\Audit\Origin;
use Quire\Clock\Instant;
use Quire\Permission\Exception\MissingAbilityException;
use Quire\Settings\Settings;
use Quire\User\CurrentUser;
use Quire\User\Security\Confirmation;
use Quire\User\UserRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Activity: who did what and when, in the admin, on the command line or in background jobs, with the
 * command that does the same. What people did, what happened automatically, or everything; searched by
 * words; narrowed to a person, an area, where it was done or dates; links from users, content and other pages narrow it to a user, a
 * subject or one request. Similar entries are folded together, and what
 * a job or command did in one go is one of them; what can be undone has "Undo", and the
 * whole of what's shown can be exported, as "quire:audit:list --format jsonl" does.
 *
 * @internal
 */
final readonly class AuditController
{
    public const string ABILITY = AuditLog::ABILITY;

    private const string CSRF_TOKEN = 'quire_admin_audit';

    private const int PER_PAGE = 50;

    /** In the session: the entry undone last, which the page goes back to once */
    private const string UNDONE = 'quire_admin_activity_undone';

    /** Whose actions: people's, and what was done on the command line; what jobs did on their own; both */
    private const array WHO = ['people', 'automatic', 'everything'];

    /** People to filter by, those who did most first */
    private const int PEOPLE = 50;

    /** Areas to filter by, as action prefixes */
    private const array AREAS = ['content.', 'user.', 'user.signed_in', 'role.', 'setting.', 'theme.', 'extension.'];

    private const array SUBJECT_TYPES = ['content', 'user', 'role', 'setting', 'theme', 'extension'];

    /** Actions folded together when they follow each other on a day, whoever did them */
    private const array FOLDED = ['user.signed_in'];

    public function __construct(
        private AuditLog $log,
        private AuditEntries $entries,
        private AuditUndo $undo,
        private LoweringQuestion $lowering,
        private UserRepository $users,
        private CurrentUser $currentUser,
        private Settings $settings,
        private Security $security,
        private UrlGeneratorInterface $urls,
        private CsrfTokenManagerInterface $csrf,
        private TranslatorInterface $translator,
        private Environment $twig,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $this->assertAllowed();
        $timezone = $this->settings->getString('site.timezone');
        $zone = new \DateTimeZone($timezone);
        $state = $this->state($request);
        $query = $this->query($state, $zone);
        $number = max(1, $request->query->getInt('page', 1));
        // One run's page shows each of its entries
        $page = '' === $state['correlation'] ? $this->log->findRuns($query, $number, self::PER_PAGE) : $this->log->find($query, $number, self::PER_PAGE);
        $url = fn (array $changes): string => $this->urls->generate('quire_admin_audit', array_filter([...$state, 'page' => null, ...$changes], static fn (mixed $value): bool => null !== $value && '' !== $value && 1 !== $value));
        $presented = $this->entries->present($page, $timezone);
        $me = $this->currentUser->get()?->id;

        $people = $this->log->countByActor(new AuditQuery(exceptActions: self::FOLDED), self::PEOPLE);

        // Who it's narrowed to can be chosen again, however little they did
        if ('' !== $state['actor'] && !isset($people[$state['actor']])) {
            $people[$state['actor']] = ['name' => $this->actorName($state['actor'], $presented), 'count' => 0];
        }

        $who = $this->who($state);
        $filtered = [] !== array_filter([...$state, 'who' => ''], static fn (string $value): bool => '' !== $value);
        $today = $this->clock->now()->setTimezone($zone)->setTime(0, 0);
        $groups = $this->groups($presented, $zone, '' === $state['correlation'] ? $this->log->runs($this->runsOf($page->entries), $query) : []);
        // Said only where it's sure: the newest page of what people did, not narrowed
        $quiet = 'people' === $who && !$filtered && 1 === $page->page && ([] === $groups || $groups[0]['date'] < $today);

        return new Response($this->twig->render('@quire_admin/audit/index.html.twig', [
            'groups' => $groups,
            'total' => $page->total,
            'state' => $state,
            'who' => $who,
            'filtered' => $filtered,
            'quiet' => $quiet,
            'automatic_today' => $quiet ? $this->log->find(new AuditQuery(since: $today, automatic: true), 1, 1)->total : 0,
            'areas' => self::AREAS,
            'origins' => array_map(static fn (Origin $origin): string => $origin->value, Origin::cases()),
            'narrowed' => $this->narrowed($state, $presented, $url),
            'people' => $people,
            'me' => $me,
            'urls' => [
                // What happens by itself is nobody's, so a chosen person isn't kept there
                'who' => array_combine(self::WHO, array_map(static fn (string $choice): string => $url(['who' => $choice, 'origin' => null, ...('automatic' === $choice ? ['actor' => null] : [])]), self::WHO)),
                'clear' => $this->urls->generate('quire_admin_audit', array_filter(['who' => $state['who']], static fn (string $value): bool => '' !== $value)),
                'export' => $this->urls->generate('quire_admin_audit_export', array_filter($state, static fn (string $value): bool => '' !== $value)),
            ],
            'retention' => $this->settings->getInt(AuditLog::RETENTION_SETTING),
            'page' => $page->page,
            'pages' => $page->pageCount(),
            'previous_url' => $page->hasPreviousPage() ? $url(['page' => $page->page - 1]) : null,
            'next_url' => $page->hasNextPage() ? $url(['page' => $page->page + 1]) : null,
            'back' => $request->getRequestUri(),
            'timezone' => $timezone,
            'undone' => $request->hasPreviousSession() ? $request->getSession()->remove(self::UNDONE) : null,
        ]), $page->page > $page->pageCount() ? Response::HTTP_NOT_FOUND : Response::HTTP_OK);
    }

    /**
     * Everything the page shows, every page of it, one JSON object per line.
     */
    public function export(Request $request): StreamedResponse
    {
        $this->assertAllowed();
        $zone = new \DateTimeZone($this->settings->getString('site.timezone'));
        // New entries would shift the pages. Times are stored rounded to the second, so a moment ahead.
        $chosen = $this->query($this->state($request), $zone);
        $query = $this->between($chosen, $chosen->since, $chosen->until ?? $this->clock->now()->modify('+1 second'));

        $response = new StreamedResponse(function () use ($query): void {
            for ($number = 1;; ++$number) {
                $page = $this->log->find($query, $number, 500);

                foreach ($page->entries as $entry) {
                    echo json_encode($entry->toArray(), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), "\n";
                }

                if (!$page->hasNextPage()) {
                    return;
                }
            }
        });
        $response->headers->set('Content-Type', 'application/x-ndjson; charset=utf-8');
        $response->headers->set('Content-Disposition', \sprintf('attachment; filename="activity-%s.jsonl"', $this->clock->now()->setTimezone($zone)->format('Y-m-d')));

        return $response;
    }

    /**
     * Undoes entries, e.g. those done together, the newest first; then back to the page.
     */
    public function undo(Request $request): Response
    {
        $this->assertAllowed();

        if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form expired. Reload the page and try again.');
        }

        $entries = array_filter(array_map($this->log->get(...), array_values(array_filter($request->request->all('entries'), \is_string(...)))));
        usort($entries, static fn (AuditEntry $a, AuditEntry $b): int => [$b->lastAt, $b->id] <=> [$a->lastAt, $a->id]);
        // Undoing that a setting keeps more is keeping less again
        $values = [];

        foreach ($entries as $entry) {
            $plan = $this->undo->plan($entry);

            if ('setting.set' === $plan?->action && \is_string($key = $plan->arguments['setting'] ?? null)) {
                $values[$key] = $plan->arguments['value'] ?? null;
            }
        }

        $question = $this->lowering->ask($request, $values, $this->urls->generate('quire_admin_audit'));

        if ($question instanceof Response) {
            return $question;
        }

        [$undone, $problems] = [0, []];

        foreach ($entries as $entry) {
            try {
                $this->undo->undo($entry);
                ++$undone;
            } catch (ActionDeniedException $e) {
                // Undoing a change of who may do what is one too: confirmed first
                if (Confirmation::REFUSAL === $e->getMessage()) {
                    return new RedirectResponse($this->urls->generate('quire_admin_confirm', ['back' => $this->urls->generate('quire_admin_audit')]), Response::HTTP_SEE_OTHER);
                }

                throw new AccessDeniedHttpException($e->getMessage(), $e);
            } catch (InvalidArgumentsException $e) {
                $problems[] = implode(' ', $e->errors);
            } catch (\LogicException|\InvalidArgumentException $e) {
                $problems[] = $e->getMessage();
            }
        }

        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);

        if ($undone > 0) {
            $session->getFlashBag()->add('success', 1 === $undone && 1 === \count($entries)
                ? $this->translator->trans('Undone: {what}', ['what' => $this->entries->summary($entries[0])], 'quire-admin')
                : $this->translator->trans('{count, plural, one {Undone.} other {# undone.}}', ['count' => $undone], 'quire-admin'));
            // Back at the entry, not at the top of the page
            $session->set(self::UNDONE, $entries[0]->id);
        }

        if ([] !== $problems || [] === $entries) {
            $problem = [] === $problems ? $this->translator->trans('the entry is gone.', [], 'quire-admin') : implode(' ', array_unique($problems));
            $session->getFlashBag()->add('error', $this->translator->trans('It couldn’t be undone: {problem}', ['problem' => $problem], 'quire-admin'));
        }

        $back = $request->request->getString('back');
        $admin = rtrim($this->urls->generate('quire_admin_dashboard'), '/');

        return new RedirectResponse(str_starts_with($back, $admin.'/') && !str_starts_with($back, '//') ? $back : $this->urls->generate('quire_admin_audit'), Response::HTTP_SEE_OTHER);
    }

    /**
     * @return array<string, string>
     */
    private function state(Request $request): array
    {
        $query = $request->query;
        $uuid = static fn (string $value): string => 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) ? $value : '';

        return [
            'who' => \in_array($query->getString('who'), self::WHO, true) ? $query->getString('who') : '',
            'q' => mb_substr(trim($query->getString('q')), 0, 200),
            'area' => \in_array($query->getString('area'), self::AREAS, true) ? $query->getString('area') : '',
            'origin' => Origin::tryFrom($query->getString('origin'))->value ?? '',
            'since' => $this->date($query->getString('since')),
            'until' => $this->date($query->getString('until')),
            'actor' => $uuid($query->getString('actor')),
            'subject_type' => \in_array($query->getString('subject_type'), self::SUBJECT_TYPES, true) ? $query->getString('subject_type') : '',
            'subject' => mb_substr($query->getString('subject'), 0, 255),
            'correlation' => $uuid($query->getString('correlation')),
        ];
    }

    /**
     * Whose actions to show: as chosen, or people's. A link to one thing's, one person's or one run's shows
     * everything about it, whoever did it.
     *
     * @param array<string, string> $state
     */
    private function who(array $state): string
    {
        return match (true) {
            '' !== $state['who'] => $state['who'],
            '' !== $state['subject'], '' !== $state['correlation'], '' !== $state['origin'], '' !== $state['actor'] => 'everything',
            default => 'people',
        };
    }

    /**
     * @param list<AuditEntry> $entries
     *
     * @return list<string> The runs of jobs and commands they stand for
     */
    private function runsOf(array $entries): array
    {
        return array_values(array_unique(array_map(static fn (AuditEntry $entry): string => $entry->correlationId, array_filter($entries, self::isRun(...)))));
    }

    /**
     * Whether a job or a command did it for nobody, as {@see AuditLog::findRuns()} takes it.
     */
    private static function isRun(AuditEntry $entry): bool
    {
        return null === $entry->actorId && Origin::Web !== $entry->origin;
    }

    /**
     * @param list<array{entry: AuditEntry, summary: string, ...}> $presented
     */
    private function actorName(string $id, array $presented): string
    {
        return $this->users->find($id)->displayName
            ?? array_find($presented, static fn (array $item): bool => $item['entry']->actorId === $id)['entry']->actorName
            ?? $id;
    }

    /**
     * @param array<string, string> $state
     */
    private function query(array $state, \DateTimeZone $zone): AuditQuery
    {
        return new AuditQuery(
            actorId: '' === $state['actor'] ? null : $state['actor'],
            subjectType: '' === $state['subject'] || '' === $state['subject_type'] ? null : $state['subject_type'],
            subjectId: '' === $state['subject'] ? null : $state['subject'],
            action: '' === $state['area'] ? null : $state['area'],
            origin: Origin::tryFrom($state['origin']),
            correlationId: '' === $state['correlation'] ? null : $state['correlation'],
            since: '' === $state['since'] ? null : Instant::parse($state['since'], $zone),
            // The whole day.
            until: '' === $state['until'] ? null : Instant::parse($state['until'], $zone)->modify('+1 day'),
            text: '' === $state['q'] ? null : $state['q'],
            textActions: '' === $state['q'] ? [] : $this->actionsSaying($state['q']),
            automatic: match ($this->who($state)) {
                'people' => false,
                'automatic' => true,
                default => null,
            },
        );
    }

    /**
     * The actions whose sentence in the admin's language says the words, e.g. "published" for
     * "content.transitioned" ("Published “…”").
     *
     * @return list<string>
     */
    private function actionsSaying(string $words): array
    {
        if (!$this->translator instanceof TranslatorBagInterface) {
            return [];
        }

        $actions = [];

        $texts = $this->translator->getCatalogue()->all('quire-admin+intl-icu') + $this->translator->getCatalogue()->all('quire-admin');

        foreach ($texts as $key => $message) {
            $key = (string) $key;

            if (str_starts_with($key, 'audit.') && 1 !== preg_match('/^audit\.(area|origin|via|detail|fold)\./', $key) && \is_string($message) && false !== mb_stripos($message, $words)) {
                // The same action, worded without a name or for one person
                $action = (string) preg_replace('/\.(?:unnamed|personal|given|taken)$/', '', $key);
                $actions[] = substr(isset($texts[$action]) ? $action : $key, 6);
            }
        }

        return array_values(array_unique($actions));
    }

    /**
     * The entries by day, newest first, with similar ones that follow each other folded together: those
     * done together (e.g. publishing several items at once), and sign-ins. What a job or command did in one
     * go has its parts ("run").
     *
     * @param list<array{entry: AuditEntry, summary: string, ...}>      $presented
     * @param array<string, list<array{entry: AuditEntry, count: int}>> $runs
     *
     * @return list<array{date: \DateTimeImmutable, cards: list<array{items: list<array{entry: AuditEntry, summary: string, ...}>, undo: list<string>, run: ?array{count: int, parts: list<array{summary: string, url: ?string}>}}>}>
     */
    private function groups(array $presented, \DateTimeZone $zone, array $runs): array
    {
        // First the cards, each one or several similar entries that follow each other on a day.
        $cards = [];

        foreach ($presented as $item) {
            $entry = $item['entry'];
            $day = $entry->lastAt->setTimezone($zone)->format('Y-m-d');
            $last = array_key_last($cards);
            $previous = null === $last ? null : $cards[$last];

            if (null !== $previous && $previous['day'] === $day && $previous['first']->action === $entry->action && ($previous['first']->correlationId === $entry->correlationId || \in_array($entry->action, self::FOLDED, true))) {
                $cards[$last]['items'][] = $item;
            } else {
                $cards[] = ['day' => $day, 'first' => $entry, 'items' => [$item]];
            }
        }

        // Then the days, and undo for a card: all of it, when each can be undone (worked out for all at once).
        $groups = [];
        $undoable = $this->undo->undoable(array_merge(...array_map(static fn (array $card): array => array_map(static fn (array $item): AuditEntry => $item['entry'], $card['items']), $cards)));

        foreach ($cards as $card) {
            $entries = array_map(static fn (array $item): AuditEntry => $item['entry'], $card['items']);
            $groups[$card['day']] ??= ['date' => Instant::parse($card['day'], $zone), 'cards' => []];
            $parts = self::isRun($card['first']) ? $runs[$card['first']->correlationId] ?? [] : [];
            $count = array_sum(array_column($parts, 'count'));
            $groups[$card['day']]['cards'][] = [
                'items' => $card['items'],
                'run' => $count < 2 ? null : [
                    'count' => $count,
                    'parts' => array_map(fn (array $part): array => ['summary' => $this->entries->ofRun($part['entry'], $part['count']), 'url' => 1 === $part['count'] ? $this->entries->subjectUrl($part['entry']) : null], $parts),
                ],
                // A run's entries aren't all here to undo
                'undo' => $count < 2 && array_all($entries, static fn (AuditEntry $entry): bool => isset($undoable[$entry->id])) ? array_map(static fn (AuditEntry $entry): string => $entry->id, $entries) : [],
            ];
        }

        return array_values($groups);
    }

    /**
     * What the links narrowed the log to, each with a link that removes it.
     *
     * @param array<string, string>                                $state
     * @param list<array{entry: AuditEntry, summary: string, ...}> $presented
     * @param \Closure(array<string, mixed>): string               $url
     *
     * @return list<array{label: string, remove_url: string}>
     */
    private function narrowed(array $state, array $presented, \Closure $url): array
    {
        $narrowed = [];

        if ('' !== $state['subject']) {
            $name = array_find($presented, static fn (array $item): bool => $item['entry']->subjectId === $state['subject'])['subject'] ?? '';
            $narrowed[] = ['label' => '' === $name ? $this->translator->trans('Only entries about one thing', [], 'quire-admin') : $this->translator->trans('About {name}', ['name' => $name], 'quire-admin'), 'remove_url' => $url(['subject' => null, 'subject_type' => null])];
        }

        if ('' !== $state['correlation']) {
            $narrowed[] = ['label' => $this->translator->trans('Done together', [], 'quire-admin'), 'remove_url' => $url(['correlation' => null])];
        }

        if ('' !== $state['actor']) {
            $name = $this->actorName($state['actor'], $presented);
            $narrowed[] = ['label' => $this->translator->trans('By {name}', ['name' => $name], 'quire-admin'), 'remove_url' => $url(['actor' => null])];
        }

        return $narrowed;
    }

    /**
     * The same query over other times.
     */
    private function between(AuditQuery $query, ?\DateTimeImmutable $since, ?\DateTimeImmutable $until): AuditQuery
    {
        return new AuditQuery($query->actorId, $query->subjectType, $query->subjectId, $query->action, $query->origin, $query->correlationId, $since, $until, $query->exceptActions, $query->text, $query->textActions, $query->automatic);
    }

    private function assertAllowed(): void
    {
        if (!$this->security->isGranted(self::ABILITY)) {
            throw MissingAbilityException::of(self::ABILITY, $this->translator->trans('Seeing the audit log takes the right to do so.', [], 'quire-admin'));
        }
    }

    private function date(string $value): string
    {
        return 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && false !== \DateTimeImmutable::createFromFormat('!Y-m-d', $value) ? $value : '';
    }
}
