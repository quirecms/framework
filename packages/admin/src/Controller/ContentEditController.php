<?php

declare(strict_types=1);

namespace Quire\Admin\Controller;

use Psr\Clock\ClockInterface;
use Quire\Admin\Content\ContentLists;
use Quire\Admin\Content\EditorState;
use Quire\Admin\Content\Form\ContentForm;
use Quire\Admin\Content\ItemVersions;
use Quire\Admin\Content\PendingChanges;
use Quire\Admin\Twig\RelativeTime;
use Quire\Content\Action\ContentAccess;
use Quire\Content\Check\CheckReport;
use Quire\Content\Check\ContentChecker;
use Quire\Content\Command\UpdatePendingRevision;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\ContentWriter;
use Quire\Content\Exception\ContentConflictException;
use Quire\Content\Exception\ContentOperationCancelledException;
use Quire\Content\Exception\InvalidContentException;
use Quire\Content\Exception\MergeConflictException;
use Quire\Content\Exception\PendingRevisionConflictException;
use Quire\Content\Exception\TransitionNotAllowedException;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Permalink\Permalinks;
use Quire\Content\Revision\Comment;
use Quire\Content\Revision\CommentThread;
use Quire\Content\Revision\Diff;
use Quire\Content\Revision\PendingRevision;
use Quire\Content\Revision\PendingRevisionComments;
use Quire\Content\Revision\PendingRevisionRepository;
use Quire\Content\Revision\PendingRevisionWriter;
use Quire\Content\Revision\PublicChangeKind;
use Quire\Content\Revision\PublicNote;
use Quire\Content\Revision\Revision;
use Quire\Content\Revision\RevisionRepository;
use Quire\Content\Revision\Snapshot;
use Quire\Content\Status;
use Quire\Content\Type\ContentTypeDefinition;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Extend\ExtenderContext;
use Quire\Formatter\Formatter;
use Quire\Permission\Exception\MissingAbilityException;
use Quire\Settings\Settings;
use Quire\Theme\ContentPreviews;
use Quire\Translation\Labels;
use Quire\User\CurrentUser;
use Quire\User\UserRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The editor: a form for a new item or an existing one, generated from its content type.
 *
 * One form, whose buttons say what to do: save, or save and take a transition (e.g. publish). Its
 * Preview opens what's on screen, saved or not, as a page of its own in a new tab. It works without
 * JavaScript; with it, the body gets a Markdown editor, and relations a search. Saving an item that someone else saved since it was opened
 * shows the form again, with what was entered, and saves nothing (CNT-024).
 *
 * Changes to a published item are the editor's own pending revision (see {@see PendingChanges}): saved
 * as they type, and live once they're published, by hand or at a set time, after a review if the site
 * asks for one. Saving a scheduled item changes what's published at its time, so it takes the ability to
 * publish.
 *
 * @internal
 */
final readonly class ContentEditController
{
    public const string CSRF_TOKEN = 'quire_admin_content_editor';

    /** Items a relation search returns */
    private const int SEARCH_RESULTS = 20;

    /** What the editor's form may ask for, besides taking a transition ("transition:<name>") */
    private const array INTENTS = ['save', 'autosave', 'discard', 'publish_changes', 'submit', 'schedule_changes', 'unschedule_changes', 'keep_mine'];

    /** Versions the scrubber shows: the latest */
    private const int SCRUBBER_VERSIONS = 30;

    public function __construct(
        private ContentTypeRegistry $types,
        private ContentRepository $content,
        private ContentWriter $writer,
        private ContentLists $lists,
        private ItemVersions $versions,
        private ContentForm $form,
        private Formatter $formatter,
        private Security $security,
        private ContentAccess $access,
        private CurrentUser $users,
        private UserRepository $userRepository,
        private Settings $settings,
        private UrlGeneratorInterface $urls,
        private CsrfTokenManagerInterface $csrf,
        private TranslatorInterface $translator,
        private Environment $twig,
        private PendingChanges $changes,
        private PendingRevisionWriter $pendingWriter,
        private PendingRevisionRepository $pendingRepository,
        private ContentChecker $checker,
        private RevisionRepository $revisions,
        private PendingRevisionComments $comments,
        private ContentPreviews $previews,
        private RelativeTime $time,
        private ClockInterface $clock,
        private Permalinks $permalinks,
        private Labels $labels,
    ) {
    }

    public function new(string $type): Response
    {
        $definition = $this->type($type);
        $this->assertCanCreate($definition);

        return $this->page($definition, null, [...$this->form->values(null), 'author_id' => $this->users->get()?->id], []);
    }

    public function create(Request $request, string $type): Response
    {
        $definition = $this->type($type);
        $this->assertCanCreate($definition);

        if ($this->tooLarge($request)) {
            return new RedirectResponse($this->urls->generate('quire_admin_content_new', ['type' => $type]), Response::HTTP_SEE_OTHER);
        }

        $this->assertToken($request);
        $intent = $this->intent($request, ['save']);
        ['values' => $values, 'errors' => $errors] = $this->form->read($definition, $request, null, files: true);

        // Whether it has a page decides what's on the site: only those who may publish choose it.
        if (!$this->changes->mayPublishType($definition)) {
            unset($values['has_page']);
        }

        if ([] !== $errors) {
            return $this->page($definition, null, $values, $errors, status: Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $item = $this->writer->create($this->form->create($definition, $values, $this->users->get()?->id));
        } catch (InvalidContentException $e) {
            return $this->page($definition, null, $values, $e->violations, status: Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (ContentOperationCancelledException $e) {
            return $this->page($definition, null, $values, ['' => $e->getMessage()], status: Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->afterSave($request, $definition, $item, $intent, $this->translator->trans('Created.', [], 'quire-admin'));
    }

    public function edit(string $type, string $id): Response
    {
        $definition = $this->type($type);

        // Nobody edits a managed type's items here: they're shown as they are, with where they come from
        if ($definition->managed) {
            return $this->view($definition, $id);
        }

        $item = $this->item($definition, $id);
        $own = $this->changes->applies($item) ? $this->changes->own($item) : null;

        return $this->page($definition, $item, $own instanceof PendingRevision ? $this->form->pendingValues($item, $own) : $this->form->values($item), [], pending: $own);
    }

    public function save(Request $request, string $type, string $id): Response
    {
        $definition = $this->type($type);
        $item = $this->item($definition, $id);

        if ($this->tooLarge($request)) {
            return new RedirectResponse($this->urls->generate('quire_admin_content_edit', ['type' => $type, 'id' => $item->id]), Response::HTTP_SEE_OTHER);
        }

        $this->assertToken($request);
        $intent = $this->intent($request, self::INTENTS);
        // Files are stored only on an explicit save: never for an autosave.
        ['values' => $values, 'errors' => $errors] = $this->form->read($definition, $request, $item, files: 'autosave' !== $intent);

        // Whether it has a page decides what's on the site: only those who may publish choose it.
        if (!$this->changes->mayPublish($item)) {
            unset($values['has_page']);
        }

        // The version the editor opened: changes saved since are someone else's.
        $opened = $request->request->getInt('version', $item->version);

        if ($this->changes->applies($item)) {
            return $this->saveChanges($request, $definition, $item, $values, $errors, $intent);
        }

        if (!$this->changes->maySave($item)) {
            throw new AccessDeniedHttpException($this->translator->trans('Changes to this item go live, which you may not do.', [], 'quire-admin'));
        }

        if ([] !== $errors) {
            return $this->page($definition, $item, $values, $errors, status: Response::HTTP_UNPROCESSABLE_ENTITY, version: $opened);
        }

        $command = $this->form->update($definition, $item, $opened, $values, $this->users->get()?->id);

        try {
            $saved = $command->isEmpty() ? $item : $this->writer->update($command);
        } catch (ContentConflictException) {
            // With the current version, so saving again replaces the other changes, knowingly.
            return $this->page($definition, $item, $values, [], status: Response::HTTP_CONFLICT, conflict: true);
        } catch (InvalidContentException $e) {
            return $this->page($definition, $item, $values, $e->violations, status: Response::HTTP_UNPROCESSABLE_ENTITY, version: $opened);
        } catch (ContentOperationCancelledException $e) {
            return $this->page($definition, $item, $values, ['' => $e->getMessage()], status: Response::HTTP_UNPROCESSABLE_ENTITY, version: $opened);
        }

        return $this->afterSave($request, $definition, $saved, $intent, $this->translator->trans('Saved.', [], 'quire-admin'));
    }

    /**
     * What the editor's form has, saved or not, as a page of its own: its title, and its text as the
     * site formats it. The editor's Preview sends its form here, to a new tab. Only who may edit the
     * item (or, for a new one, create one of its type) sees it; it's never cached or indexed.
     */
    public function previewPage(Request $request, string $type): Response
    {
        $definition = $this->type($type);
        $this->assertToken($request);
        $id = $request->request->getString('id');
        $item = '' === $id ? null : $this->item($definition, $id);

        if (!$item instanceof Content) {
            $this->assertCanCreate($definition);
        }

        $response = new Response($this->twig->render('@quire_admin/content/preview.html.twig', [
            'type' => $definition,
            'title' => trim((string) preg_replace('/\s+/', ' ', $request->request->getString('title'))),
            'body' => $this->preview(str_replace("\r\n", "\n", $request->request->getString('body')), $item),
        ]));
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    /**
     * What the content checks find in the form's values, as the editor's panel shows it, for updating it
     * as the editor types.
     */
    public function checksFragment(Request $request, string $type): Response
    {
        $definition = $this->type($type);
        $this->assertToken($request);
        $id = $request->request->getString('id');
        $item = '' === $id ? null : $this->item($definition, $id);
        ['values' => $values] = $this->form->read($definition, $request);

        return new Response($this->twig->render('@quire_admin/content/_checks.html.twig', ['checks' => $this->checks($definition, $item, $values)]));
    }

    /**
     * Where the item will appear, for the form's values: its card in lists, in search results and when
     * shared, as the editor's side column shows them while it's written.
     */
    public function placementFragment(Request $request, string $type): Response
    {
        $definition = $this->type($type);
        $this->assertToken($request);
        $id = $request->request->getString('id');
        $item = '' === $id ? null : $this->item($definition, $id);
        ['values' => $values] = $this->form->read($definition, $request);

        return new Response($this->twig->render('@quire_admin/content/_placement.html.twig', ['placement' => $this->placement($definition, $item, $values)]));
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array{has_page: bool, card: string, title: string, site: string, description: ?string, url: string, address: string, from_title: bool, slug: string, breadcrumb: list<string>, image: ?string, domain: string}
     */
    private function placement(ContentTypeDefinition $type, ?Content $item, array $values): array
    {
        $preview = $this->previewItem($type, $item, $values);
        $hasPage = $this->permalinks->hasPage($preview);

        try {
            $card = $this->previews->cardDocument($preview);
            // Without a page, it isn't in search results and can't be shared
            $tags = $hasPage ? $this->previews->seo($preview) : null;
        } catch (\Throwable $e) {
            // E.g. a theme whose card needs what a preview doesn't have: the editor still works.
            $card = \sprintf('<!doctype html><p>%s</p>', htmlspecialchars($this->translator->trans('The theme couldn\'t show the card: {problem}', ['problem' => $e->getMessage()], 'quire-admin')));
            $tags = null;
        }

        $url = $tags->canonicalUrl ?? '';
        $host = (string) parse_url($url, \PHP_URL_HOST);
        $segments = array_values(array_filter(explode('/', (string) parse_url($url, \PHP_URL_PATH)), static fn (string $segment): bool => '' !== $segment));
        // A new item's address follows its title until a slug is written; before either, its end is "…".
        $fromTitle = !$item instanceof Content && '' === ($values['slug'] ?? '');
        $address = (string) preg_replace('~^https?://~', '', $url);

        if ($fromTitle && '' === trim(\is_string($values['title'] ?? null) ? $values['title'] : '')) {
            $address = (string) preg_replace('~/'.preg_quote($preview->slug, '~').'(/?)$~', '/…$1', $address);
        }

        return [
            'has_page' => $hasPage,
            'card' => $card,
            'title' => $tags->title ?? $preview->title,
            'site' => $tags->siteName ?? $this->settings->getString('site.title'),
            'description' => $tags?->description,
            'url' => $url,
            // The address as the editor shows it: without the scheme.
            'address' => $address,
            'from_title' => $fromTitle,
            // The slug saving would give it: for a new item, made from the title until one is written.
            'slug' => $preview->slug,
            // As search engines show where a page is: the site, then the path without the page itself.
            'breadcrumb' => [$host, ...\array_slice($segments, 0, -1)],
            'image' => $tags?->imageUrl,
            'domain' => $host,
        ];
    }

    /**
     * The item as the form would save it, with the slug saving would give it.
     *
     * @param array<string, mixed> $values
     */
    private function previewItem(ContentTypeDefinition $type, ?Content $item, array $values): Content
    {
        /** @var array{title: string, slug: string, body: string, excerpt: ?string, parent_id: ?string, position: ?int, author_id?: ?string, fields: array<string, mixed>} $form */
        $form = $values;

        if ('' === $form['slug'] && !$item instanceof Content) {
            $slug = new AsciiSlugger()->slug($form['title'], '-', str_replace('-', '_', $this->settings->getString('site.locale')))->lower()->toString();
            $form['slug'] = '' === $slug ? 'untitled' : $slug;
        }

        return $this->form->preview($type, $item, $form, $this->users->get()?->id);
    }

    /**
     * The versions of the item, oldest first, for the editor's scrubber: the live one marked.
     *
     * @return array{count: int, versions: list<array{id: string, version: int, at: \DateTimeImmutable, label: string, live: bool}>}
     */
    private function scrubber(Content $item): array
    {
        $revisions = $this->revisions->forContent($item->id, 200);
        $names = $this->changes->names(array_map(static fn (Revision $revision): ?string => $revision->authorId, $revisions));
        $versions = [];
        // What visitors see: the newest revision up to the item's version (publishing doesn't make one).
        $liveId = Status::PUBLISHED === $item->status ? array_find($revisions, static fn (Revision $revision): bool => $revision->contentVersion <= $item->version)?->id : null;

        foreach (array_reverse(\array_slice($revisions, 0, self::SCRUBBER_VERSIONS)) as $revision) {
            $live = $revision->id === $liveId;
            $versions[] = [
                'id' => $revision->id,
                'version' => $revision->contentVersion,
                'at' => $revision->createdAt,
                'label' => $this->time->text($revision->createdAt).(null === $revision->authorId ? '' : ' · '.($names[$revision->authorId] ?? '')).($live ? ' · '.$this->translator->trans('live version', [], 'quire-admin') : ''),
                'live' => $live,
            ];
        }

        return ['count' => \count($revisions), 'versions' => $versions];
    }

    /**
     * @param array<string, mixed> $values
     */
    private function checks(ContentTypeDefinition $type, ?Content $item, array $values): CheckReport
    {
        /** @var array{title: string, slug: string, body: string, excerpt: ?string, parent_id: ?string, position: ?int, author_id?: ?string, fields: array<string, mixed>} $form */
        $form = $values;

        return $this->checker->check($this->form->preview($type, $item, $form, $this->users->get()?->id));
    }

    /**
     * Items of the given types that match the words, for a relation's search: those the user may see
     * in the types' lists, or the published ones.
     */
    public function search(Request $request): JsonResponse
    {
        $results = [];
        $terms = trim($request->query->getString('q'));
        // Only what visitors see, e.g. for the homepage: never a draft, even to who may edit it
        $published = $request->query->getBoolean('published');

        foreach (array_filter(explode(',', $request->query->getString('types')), $this->types->has(...)) as $type) {
            $definition = $this->types->get($type);
            $query = $this->lists->canList($definition) ? $this->lists->query($definition) : $this->content->query($type);

            if ($published) {
                $query = $query->where('status', '=', Status::PUBLISHED);
            }

            foreach ($query->search($terms, prefix: true)->limit(self::SEARCH_RESULTS)->get() as $item) {
                $rank = $item->attributes['search_rank'] ?? 0.0;
                $results[] = ['id' => $item->id, 'title' => $item->title, 'label' => \sprintf('%s (%s%s)', $item->title, $definition->label, Status::PUBLISHED === $item->status ? '' : ', '.$this->lists->statusLabel($item->status)), 'rank' => is_numeric($rank) ? (float) $rank : 0.0];
            }
        }

        usort($results, static fn (array $a, array $b): int => $b['rank'] <=> $a['rank']);

        return new JsonResponse(array_map(static fn (array $result): array => ['id' => $result['id'], 'label' => $result['label'], 'title' => $result['title']], \array_slice($results, 0, self::SEARCH_RESULTS)));
    }

    /**
     * Saves the form to the user's pending revision of a published item, then does what the button says:
     * publish, submit for review, schedule, or keep their version where it conflicts.
     *
     * @param array<string, mixed>  $values
     * @param array<string, string> $errors
     */
    private function saveChanges(Request $request, ContentTypeDefinition $type, Content $item, array $values, array $errors, string $intent): Response
    {
        $own = $this->changes->own($item);
        // The version of the user's changes the editor has: empty when it was opened before they had any.
        $sent = $request->request->getString('pending_version');
        $pendingVersion = ctype_digit($sent) ? (int) $sent : null;
        // The item's version the editor was opened at: its text is based on that one.
        $opened = $request->request->getInt('version', $item->version);
        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);

        // Changes the editor never showed (saved in another tab after it was opened) are only replaced
        // knowingly: the conflict page says so, and its form has them.
        if ($own instanceof PendingRevision && $pendingVersion !== $own->version) {
            return $this->page($type, $item, $values, [], status: Response::HTTP_CONFLICT, conflict: true, version: $opened, pending: $own);
        }

        if ('discard' === $intent) {
            if ($own instanceof PendingRevision) {
                $this->pendingWriter->discard($own->id, $this->users->get()?->id);
                $session->getFlashBag()->add('success', $this->translator->trans('Your changes are discarded.', [], 'quire-admin'));
            }

            return $this->toEditor($type, $item);
        }

        if ([] !== $errors) {
            return $this->page($type, $item, $values, $errors, status: Response::HTTP_UNPROCESSABLE_ENTITY, version: $opened, pending: $own, pendingVersion: $pendingVersion);
        }

        // Publishing what visitors see already, with no changes of the user's: none are made for it
        /** @var array{title: string, slug: string, body: string, excerpt: ?string, parent_id: ?string, position: ?int, author_id?: ?string, fields: array<string, mixed>} $values */
        if ('publish_changes' === $intent && !$own instanceof PendingRevision && Diff::between(Snapshot::of($item), Snapshot::of($this->form->preview($type, $item, $values)))->isEmpty()) {
            $this->afterFields($type, $request, $item);
            $session->getFlashBag()->add('success', $this->translator->trans('Nothing new to publish', [], 'quire-admin'));

            return $this->toEditor($type, $item);
        }

        try {
            // The user's first save: their changes start from the version the editor was opened at, so
            // what was published since is kept when they're published, not taken back. Also when
            // the changes this editor saved before were published or discarded elsewhere meanwhile.
            $pending = $own ?? $this->pendingWriter->create($item->id, $this->users->get()?->id, baseVersion: $opened);
            /** @var array{title: string, slug: string, body: string, excerpt: ?string, parent_id: ?string, position: ?int, author_id?: ?string, fields: array<string, mixed>} $values */
            $command = $this->form->pendingUpdate($type, $pending, $pending->version, $values);
            $pending = $command->isEmpty() ? $pending : $this->pendingWriter->update($command);
        } catch (PendingRevisionConflictException) {
            // Saved elsewhere at the same moment, e.g. in another tab: saving again replaces that, knowingly.
            return $this->page($type, $item, $values, [], status: Response::HTTP_CONFLICT, conflict: true, version: $opened, pending: $this->changes->own($item));
        } catch (ContentConflictException) {
            // The version the editor was opened at isn't kept any more: what changed since can't be told
            // apart from the user's own changes. Saving again starts from the live version, knowingly.
            return $this->page($type, $item, $values, [], status: Response::HTTP_CONFLICT, pending: $own, stale: true);
        } catch (InvalidContentException $e) {
            return $this->page($type, $item, $values, $e->violations, status: Response::HTTP_UNPROCESSABLE_ENTITY, version: $opened, pending: $own, pendingVersion: $pendingVersion);
        }

        if ('autosave' === $intent) {
            return new JsonResponse([
                'pending_version' => $pending->version,
                'saved_at' => $pending->updatedAt->setTimezone($this->timezone())->format('H:i'),
                // Published since the changes started: kept, and the editor says so (VERIFY-NEW-04).
                'live_changed' => $this->changes->liveChanged($item, $pending),
                // Typed and taken back: what visitors see already, so nothing to publish
                'nothing_new' => EditorState::nothingNew($item, $pending),
            ]);
        }

        $this->afterFields($type, $request, $item, $pending);
        $actor = $this->users->get()?->id;

        try {
            $message = match ($intent) {
                'publish_changes' => $this->publishChanges($item, $pending, $actor, $this->publicNote($request)),
                'submit' => $this->submitChanges($pending, $actor),
                'schedule_changes' => $this->scheduleChanges($item, $pending, $this->publishAt($request), $actor),
                'unschedule_changes' => $this->scheduleChanges($item, $pending, null, $actor),
                'keep_mine' => $this->keepMine($item, $pending),
                default => $this->translator->trans('Your changes are saved. Visitors see them once they\'re published.', [], 'quire-admin'),
            };
        } catch (MergeConflictException $e) {
            $session->getFlashBag()->add('success', $this->translator->trans('Your changes are saved.', [], 'quire-admin'));

            return $this->page($type, $item, $this->form->pendingValues($item, $pending), [], status: Response::HTTP_CONFLICT, pending: $pending, mergeConflicts: $e->conflicts);
        } catch (InvalidContentException $e) {
            return $this->page($type, $item, $this->form->pendingValues($item, $pending), $e->violations, status: Response::HTTP_UNPROCESSABLE_ENTITY, pending: $pending);
        } catch (AccessDeniedHttpException $e) {
            $session->getFlashBag()->add('success', $this->translator->trans('Your changes are saved.', [], 'quire-admin'));
            $session->getFlashBag()->add('error', $e->getMessage());

            return $this->toEditor($type, $item);
        }

        $session->getFlashBag()->add('success', $message);

        return $this->toEditor($type, $item);
    }

    /**
     * @throws MergeConflictException
     * @throws InvalidContentException
     */
    /**
     * What readers are told about the change, from the publish popover: nothing, or an update or a
     * correction with its note.
     *
     * @throws InvalidContentException when a kind is chosen without a note, or the note is too long
     */
    private function publicNote(Request $request): ?PublicNote
    {
        $kind = PublicChangeKind::tryFrom((string) $request->request->get('public_kind', ''));

        return null === $kind ? null : new PublicNote($kind, (string) $request->request->get('public_note', ''));
    }

    private function publishChanges(Content $item, PendingRevision $pending, ?string $actor, ?PublicNote $note = null): string
    {
        // Visitors see these already: publishing them would change nothing, and log a change that isn't one
        if (EditorState::nothingNew($item, $pending)) {
            return $this->translator->trans('Nothing new to publish', [], 'quire-admin');
        }

        $can = $this->changes->canPublish($item, $pending);

        if (true !== $can) {
            throw new AccessDeniedHttpException($can);
        }

        $this->writer->publishPendingRevision($pending->id, $pending->version, $actor, $note);

        return $this->translator->trans('Your changes are published.', [], 'quire-admin');
    }

    private function submitChanges(PendingRevision $pending, ?string $actor): string
    {
        $this->pendingWriter->submit($pending->id, $pending->version, $actor);

        return $this->translator->trans('Your changes are waiting for a review.', [], 'quire-admin');
    }

    private function scheduleChanges(Content $item, PendingRevision $pending, ?\DateTimeImmutable $at, ?string $actor): string
    {
        if (!$this->changes->mayPublish($item)) {
            throw MissingAbilityException::of(ContentLists::ability($this->types->get($item->type), 'publish'), $this->translator->trans('Publishing takes the right to publish; ask someone who has it.', [], 'quire-admin'));
        }

        $pending = $this->pendingWriter->schedule($pending->id, $pending->version, $at, $actor);

        return $pending->publishAt instanceof \DateTimeImmutable
            ? $this->translator->trans('Your changes will be published on {date}.', ['date' => $pending->publishAt->setTimezone($this->timezone())->format('Y-m-d H:i')], 'quire-admin')
            : $this->translator->trans('Your changes are no longer scheduled.', [], 'quire-admin');
    }

    /**
     * Resolves conflicts with changes published since the pending revision started: the merge keeps
     * those changes, and the user's where they conflict.
     */
    private function keepMine(Content $item, PendingRevision $pending): string
    {
        $merged = $this->pendingRepository->merge($pending)->result;
        $this->pendingWriter->update(new UpdatePendingRevision($pending->id, $pending->version)
            ->title($merged->title)
            ->body($merged->body, $merged->bodyFormat)
            ->excerpt($merged->excerpt)
            ->fields($merged->fields)
            ->rebase($item->version));

        return $this->translator->trans('Your version replaces the conflicting changes. Publish your changes again.', [], 'quire-admin');
    }

    private function timezone(): \DateTimeZone
    {
        try {
            return new \DateTimeZone($this->settings->getString('site.timezone'));
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }

    /**
     * What the fields' widgets do once the item is saved; one that fails doesn't stop what comes next.
     */
    private function afterFields(ContentTypeDefinition $type, Request $request, Content $item, ?PendingRevision $changes = null): void
    {
        foreach ($this->form->saved($type, $request, $item, $changes) as $field) {
            $session = $request->getSession();
            \assert($session instanceof FlashBagAwareSessionInterface);
            $session->getFlashBag()->add('error', $this->translator->trans('It\'s saved, but not everything “{field}” does with it worked; it\'s in the log.', ['field' => null === $field->label ? $field->name : $this->labels->owned($field->label, $field->owner)], 'quire-admin'));
        }
    }

    private function afterSave(Request $request, ContentTypeDefinition $type, Content $item, string $intent, string $message): RedirectResponse
    {
        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);
        $this->afterFields($type, $request, $item);

        if (str_starts_with($intent, 'transition:')) {
            $transition = substr($intent, \strlen('transition:'));

            if (!\array_key_exists($intent, $this->transitions($type, $item))) {
                $session->getFlashBag()->add('success', $message);
                $session->getFlashBag()->add('error', $this->translator->trans('This isn\'t possible for it now.', [], 'quire-admin'));

                return $this->toEditor($type, $item);
            }

            try {
                $at = Status::SCHEDULE === $transition ? $this->publishAt($request) : null;
                $item = $this->writer->transition($item->id, $item->version, $transition, $at);
                $message = $this->translator->trans('Saved, and the status is now: {status}.', ['status' => $this->lists->statusLabel($item->status)], 'quire-admin');
            } catch (TransitionNotAllowedException|InvalidContentException|ContentOperationCancelledException $e) {
                $session->getFlashBag()->add('success', $message);
                $session->getFlashBag()->add('error', $e instanceof InvalidContentException ? implode(' ', $e->violations) : $e->getMessage());

                return $this->toEditor($type, $item);
            }
        }

        $session->getFlashBag()->add('success', $message);

        return $this->toEditor($type, $item);
    }

    private function toEditor(ContentTypeDefinition $type, Content $item): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate('quire_admin_content_edit', ['type' => $type->id, 'id' => $item->id]), Response::HTTP_SEE_OTHER);
    }

    /**
     * @throws InvalidContentException
     */
    private function publishAt(Request $request): \DateTimeImmutable
    {
        $text = $request->request->getString('publish_at');

        try {
            $timezone = new \DateTimeZone($this->settings->getString('site.timezone'));
        } catch (\Exception) {
            $timezone = new \DateTimeZone('UTC');
        }

        $at = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $text, $timezone);

        return false !== $at ? $at : throw InvalidContentException::single('published_at', $this->translator->trans('Choose when to publish it.', [], 'quire-admin'));
    }

    /**
     * @param array<string, mixed>       $values
     * @param array<string, string>      $errors
     * @param array<string, string>|null $mergeConflicts Why publishing the changes conflicted, by property
     */
    private function page(ContentTypeDefinition $type, ?Content $item, array $values, array $errors, int $status = Response::HTTP_OK, bool $conflict = false, ?int $version = null, ?PendingRevision $pending = null, ?int $pendingVersion = null, ?array $mergeConflicts = null, bool $stale = false): Response
    {
        /** @var array<string, mixed> $fieldValues */
        $fieldValues = \is_array($values['fields'] ?? null) ? $values['fields'] : [];
        $layout = $this->form->layout($type, $fieldValues);
        $entry = function (FieldDefinition $field) use ($type, $fieldValues, $errors): array {
            $error = $errors['fields.'.$field->name] ?? null;
            $value = $fieldValues[$field->name] ?? null;
            $applies = $type->applies($field, $fieldValues);

            return [
                'field' => $field,
                'label' => $field->label ?? ucfirst(str_replace('_', ' ', $field->name)),
                'control' => $this->form->control($field, $error, $this->form->widget($field), $applies),
                'html' => $this->form->render($field, $value, $error, $applies),
                'error' => $error,
                'filled' => null !== $value && '' !== $value && [] !== $value,
            ];
        };
        $fields = array_map(static fn (array $list): array => array_map($entry, $list), $layout['shown']);
        $otherKinds = array_map(static fn (array $list): array => array_map($entry, $list), $layout['other']);
        // Each group's label, in its declarer's language domain, its place, and its condition for the browser
        $groups = [];
        $owners = [];

        foreach ($type->fields as $field) {
            $owners[$field->group ?? ''] ??= $field->owner;
        }

        foreach (array_keys($this->form->groups($type)) as $position => $group) {
            $declared = '' === $group ? null : $type->group($group);
            $condition = $declared instanceof \Quire\Content\Type\GroupDefinition ? array_key_first($declared->onlyWhen) : null;
            $groups[$group] = [
                'label' => '' === $group ? null : $this->labels->owned($declared->label ?? $group, $declared->owner ?? $owners[$group] ?? ExtenderContext::CORE),
                'position' => $position,
                'field' => $condition,
                'choices' => null === $condition ? [] : array_map(strval(...), $declared->onlyWhen[$condition] ?? []),
            ];
        }

        $kind = $layout['kind'];
        $kindValue = null === $kind ? null : $fieldValues[$kind->name] ?? null;

        // Choosing the author is editing any item: for this one when it exists
        $editAny = $item instanceof Content ? $this->access->may($type->id, 'edit_any', $item) : $this->access->may($type->id, 'edit_any');
        $changes = $item instanceof Content && $this->changes->applies($item);
        $liveChanged = $changes && ($pending instanceof PendingRevision ? $this->changes->liveChanged($item, $pending) : ($version ?? $item->version) !== $item->version);
        $state = EditorState::of($item, $pending, $changes, $liveChanged, $this->clock->now());
        $threads = $pending instanceof PendingRevision ? $this->comments->threads($pending) : [];
        $others = $changes ? $this->changes->others($item) : [];

        return new Response($this->twig->render('@quire_admin/content/edit.html.twig', [
            'type' => $type,
            'item' => $item,
            'multipart' => $this->form->acceptsFiles($type),
            'version' => $version ?? $item?->version,
            'values' => $values,
            'errors' => $errors,
            'fields' => $fields,
            'other_kinds' => $otherKinds,
            'groups' => $groups,
            'kind' => null === $kind ? null : $entry($kind),
            'kind_label' => \is_scalar($kindValue) && '' !== $kindValue ? (string) $kindValue : null,
            'transitions' => $item instanceof Content ? $this->transitions($type, $item) : $this->newTransitions($type),
            // Changes to a published item only need the right to edit it: they're published separately.
            'can_save' => !$item instanceof Content || $changes || $this->changes->maySave($item),
            'authors' => $type->has('author') && $editAny ? $this->authors(\is_string($values['author_id'] ?? null) ? $values['author_id'] : null) : [],
            'parents' => $type->has('hierarchical') ? $this->parents($type, $item) : [],
            // Whether it has a page of its own: chosen by those who may publish, ticked as it is or as written
            'has_page' => [
                'shown' => $item instanceof Content ? $this->changes->mayPublish($item) : $this->changes->mayPublishType($type),
                'on' => \array_key_exists('has_page', $values) ? $values['has_page'] ?? $type->pages : ($item instanceof Content ? $item->hasPage : null) ?? $type->pages,
                'default' => $type->pages,
            ],
            'conflict' => $conflict,
            'stale' => $stale,
            'checks' => $this->checks($type, $item, $values),
            'placement' => $this->placement($type, $item, $values),
            'scrubber' => $item instanceof Content ? $this->scrubber($item) : null,
            'versions' => $item instanceof Content ? $this->versions->of($type, $item) : ['versions' => [], 'more' => false],
            // The live text, which the manuscript shows the changes against.
            'live_body' => $changes && $pending instanceof PendingRevision ? $item->body : null,
            'threads' => $threads,
            'thread_names' => $this->changes->names(array_merge([], ...array_map(static fn (CommentThread $thread): array => array_map(static fn (Comment $comment): ?string => $comment->authorId, [$thread->comment, ...$thread->replies]), $threads))),
            'timezone' => $this->settings->getString('site.timezone'),
            'state' => $state,
            // More…: what the person may do there (each action checks again)
            'more' => $item instanceof Content && !$item->isTrashed() ? [
                'unpublish' => $state->isLive() && $this->access->mayPublish($item),
                'duplicate' => $this->security->isGranted(ContentLists::ability($type, 'create')),
            ] : [],
            'changes' => $changes ? [
                'pending' => $pending,
                'version' => $pendingVersion ?? $pending?->version,
                'state' => $pending instanceof PendingRevision ? $this->changes->stateLabel($pending->state) : null,
                'can_publish' => $pending instanceof PendingRevision ? $this->changes->canPublish($item, $pending) : $this->changes->mayPublish($item),
                'may_publish' => $this->changes->mayPublish($item),
                'approval' => $this->changes->approvalRequired(),
                'merge_conflicts' => $mergeConflicts,
                // Published since the user's changes started, or since this editor was opened
                'live_changed' => $liveChanged,
                'earlier' => $this->changes->earlier($item),
                'others' => $others,
                'names' => $this->changes->names([$pending?->scheduledBy, ...array_map(static fn (PendingRevision $other): ?string => $other->authorId, $others)]),
            ] : null,
        ]), $status);
    }

    /**
     * The transitions offered next to "Save" for the item, as list actions take them.
     *
     * @return array<string, string> Labels, by "transition:<name>"
     */
    private function transitions(ContentTypeDefinition $type, Content $item): array
    {
        $actions = array_filter($this->lists->actions($type, $item), static fn (string $action): bool => str_starts_with($action, 'transition:'), \ARRAY_FILTER_USE_KEY);

        // Scheduling needs a date, which the editor asks for.
        if (Status::DRAFT === $item->status && $type->has('scheduling') && $this->access->mayPublish($item)) {
            $actions['transition:'.Status::SCHEDULE] = $this->translator->trans('transition.schedule', [], 'quire-admin');
        }

        return $actions;
    }

    /**
     * @return array<string, string>
     */
    private function newTransitions(ContentTypeDefinition $type): array
    {
        // What a new item is once it's saved: a draft of the user's.
        $now = $this->clock->now();
        $draft = new Content(
            id: '00000000-0000-0000-0000-000000000000', type: $type->id, status: Status::DRAFT, locale: $this->settings->getString('site.locale'),
            translationGroupId: null, title: '', slug: '', path: '', parentId: null, position: 0, excerpt: null, body: '',
            bodyFormat: 'markdown', fields: [], authorId: $this->users->get()?->id, version: 1, publishedAt: null,
            createdAt: $now, updatedAt: $now, deletedAt: null,
        );

        return $this->transitions($type, $draft);
    }

    /**
     * @return list<array{id: string, label: string}>
     */
    private function authors(?string $current): array
    {
        $authors = [];

        foreach ($this->userRepository->all(limit: 200) as $user) {
            $authors[$user->id] = $user->displayName;
        }

        if (null !== $current && !isset($authors[$current]) && ($user = $this->userRepository->find($current)) instanceof \Quire\User\User) {
            $authors[$user->id] = $user->displayName;
        }

        asort($authors, \SORT_NATURAL | \SORT_FLAG_CASE);

        return array_map(static fn (string $id, string $name): array => ['id' => $id, 'label' => $name], array_keys($authors), $authors);
    }

    /**
     * @return list<array{id: string, label: string}>
     */
    private function parents(ContentTypeDefinition $type, ?Content $item): array
    {
        $parents = [];

        foreach ($this->lists->query($type)->orderBy('title')->limit(500)->get() as $candidate) {
            if (!$item instanceof Content || ($candidate->id !== $item->id && !str_starts_with($candidate->path.'/', $item->path.'/'))) {
                $parents[] = ['id' => $candidate->id, 'label' => $candidate->title];
            }
        }

        return $parents;
    }

    private function preview(string $body, ?Content $item): string
    {
        try {
            return $this->formatter->render($body, $item->bodyFormat ?? 'markdown', 'content', $item);
        } catch (\Throwable $e) {
            return \sprintf('<p class="q-notice q-notice--error">%s</p>', htmlspecialchars($this->translator->trans('The preview failed: {problem}', ['problem' => $e->getMessage()], 'quire-admin')));
        }
    }

    private function view(ContentTypeDefinition $type, string $id): Response
    {
        $item = $this->lists->query($type, withTrashed: true)->where('id', $id)->first();

        if (!$item instanceof Content) {
            throw new NotFoundHttpException(\sprintf('There\'s no %s with the ID "%s".', strtolower($type->label), $id));
        }

        $link = null === $type->sourceLink ? null : $item->fields[$type->sourceLink] ?? null;
        // Synced from elsewhere: only a web address is a link, never e.g. "javascript:"
        $link = \is_string($link) && \in_array(strtolower((string) parse_url($link, \PHP_URL_SCHEME)), ['http', 'https'], true) ? $link : null;

        return new Response($this->twig->render('@quire_admin/content/view.html.twig', [
            'type' => $type,
            'item' => $item,
            'fields' => $this->form->readOnly($type, $item->fields),
            'source' => null === $type->source ? null : $this->labels->owned($type->source, $type->owner),
            'link' => $link,
            'versions' => $this->versions->of($type, $item),
        ]));
    }

    private function type(string $id): ContentTypeDefinition
    {
        if (!$this->types->has($id)) {
            throw new NotFoundHttpException(\sprintf('There\'s no content type "%s".', $id));
        }

        $type = $this->types->get($id);

        if (!$this->lists->canList($type)) {
            throw new MissingAbilityException($this->lists->listAbilities($type), \sprintf('You may not edit any %s.', strtolower($type->pluralLabel)));
        }

        return $type;
    }

    private function item(ContentTypeDefinition $type, string $id): Content
    {
        $item = $this->lists->query($type, withTrashed: true)->where('id', $id)->first();

        if (!$item instanceof Content) {
            throw new NotFoundHttpException(\sprintf('There\'s no %s with the ID "%s" that you may edit.', strtolower($type->label), $id));
        }

        // Rules decide on the item too: e.g. nobody edits a locked one
        if (!$this->access->mayEdit($item)) {
            throw new AccessDeniedHttpException(\sprintf('You may not edit this %s.', strtolower($type->label)));
        }

        return $item;
    }

    private function assertCanCreate(ContentTypeDefinition $type): void
    {
        if (!$this->security->isGranted(ContentLists::ability($type, 'create'))) {
            throw MissingAbilityException::of(ContentLists::ability($type, 'create'), \sprintf('You may not create %s.', strtolower($type->pluralLabel)));
        }
    }

    /**
     * Whether PHP dropped the form because it was larger than post_max_size: it then gets no fields and no
     * files, only the length it refused. Says so, instead of an expired form.
     */
    private function tooLarge(Request $request): bool
    {
        if (0 !== $request->request->count() || 0 !== $request->files->count() || $request->server->getInt('CONTENT_LENGTH') <= 0) {
            return false;
        }

        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);
        $session->getFlashBag()->add('error', $this->translator->trans('The files were larger than the server accepts ({size}), so nothing was saved. Choose smaller files.', ['size' => \ini_get('post_max_size')], 'quire-admin'));

        return true;
    }

    /**
     * What the form asks for, if it's something the editor asks: anything else (e.g. from a page loaded
     * before an update that changed its buttons) saves nothing.
     *
     * @param list<string> $known
     */
    private function intent(Request $request, array $known): string
    {
        $intent = $request->request->getString('intent', 'save');

        if (!\in_array($intent, $known, true) && !str_starts_with($intent, 'transition:')) {
            throw new BadRequestHttpException($this->translator->trans('This page is out of date: reload it. Nothing was saved.', [], 'quire-admin'));
        }

        return $intent;
    }

    private function assertToken(Request $request): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form expired. Reload the page and try again.');
        }
    }
}
