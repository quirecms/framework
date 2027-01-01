<?php

declare(strict_types=1);

namespace Quire\Admin\Controller;

use Quire\Action\Actions;
use Quire\Action\Exception\ActionDeniedException;
use Quire\Action\Exception\InvalidArgumentsException;
use Quire\Admin\Content\ContentLists;
use Quire\Admin\Content\PendingChanges;
use Quire\Admin\Content\SideBySide;
use Quire\Content\Check\CheckResult;
use Quire\Content\Check\ContentChecker;
use Quire\Content\Command\UpdateContent;
use Quire\Content\Content;
use Quire\Content\ContentFiles;
use Quire\Content\ContentWriter;
use Quire\Content\Exception\ContentConflictException;
use Quire\Content\Exception\ContentNotFoundException;
use Quire\Content\Exception\ContentOperationCancelledException;
use Quire\Content\Exception\InvalidContentException;
use Quire\Content\Exception\MergeConflictException;
use Quire\Content\Exception\PendingRevisionConflictException;
use Quire\Content\Revision\Diff;
use Quire\Content\Revision\DiffLine;
use Quire\Content\Revision\PendingRevision;
use Quire\Content\Revision\PendingRevisionComments;
use Quire\Content\Revision\PendingRevisionRepository;
use Quire\Content\Revision\PendingRevisionWriter;
use Quire\Content\Revision\PublicChangeKind;
use Quire\Content\Revision\PublicNote;
use Quire\Content\Revision\Review;
use Quire\Content\Revision\Revision;
use Quire\Content\Revision\RevisionRepository;
use Quire\Content\Revision\Snapshot;
use Quire\Content\Revision\Verdict;
use Quire\Content\Type\ContentTypeDefinition;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Permission\Exception\MissingAbilityException;
use Quire\Settings\Settings;
use Quire\Translation\Labels;
use Quire\User\CurrentUser;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * What changes an item: the changes waiting to be published (a pending revision's diff, whether it merges
 * with what's published, its reviews), the item's history of revisions, and restoring one of them. Also
 * saves the item's address and place, which change it right away.
 *
 * @internal
 *
 * A diff's lines have operation, text, old and new numbers, or operation "skip" and the count of lines left out
 *
 * @phpstan-type DiffView array{properties: list<array{name: string, old: string, new: string}>, lines: list<array<string, int|string|null>>}
 */
final readonly class ContentChangesController
{
    /** Unchanged lines shown around each change of the text */
    private const int CONTEXT = 3;

    public function __construct(
        private ContentTypeRegistry $types,
        private ContentLists $lists,
        private PendingChanges $changes,
        private PendingRevisionRepository $pending,
        private PendingRevisionWriter $pendingWriter,
        private RevisionRepository $revisions,
        private ContentFiles $files,
        private ContentWriter $writer,
        private CurrentUser $users,
        private Settings $settings,
        private UrlGeneratorInterface $urls,
        private CsrfTokenManagerInterface $csrf,
        private Labels $labels,
        private TranslatorInterface $translator,
        private Environment $twig,
        private ContentChecker $checker,
        private Actions $actions,
        private PendingRevisionComments $comments,
    ) {
    }

    public function changes(string $type, string $id, string $pending): Response
    {
        $definition = $this->type($type);
        $item = $this->item($definition, $id);
        $revision = $this->pendingRevision($item, $pending);

        return $this->changesPage($definition, $item, $revision);
    }

    public function act(Request $request, string $type, string $id, string $pending): Response
    {
        $definition = $this->type($type);
        $item = $this->item($definition, $id);
        $revision = $this->pendingRevision($item, $pending);
        $this->assertToken($request);
        $intent = $request->request->getString('intent');
        $message = trim($request->request->getString('message'));
        $expected = $request->request->getInt('version', $revision->version);
        $actor = $this->users->get()?->id;
        $flash = $this->flash($request);

        try {
            switch ($intent) {
                case 'approve':
                case 'request_changes':
                case 'comment':
                    if (!$this->changes->mayReview($item)) {
                        throw MissingAbilityException::of(ContentLists::ability($definition, 'review'), $this->translator->trans('You may not review these changes.', [], 'quire-admin'));
                    }

                    if ('approve' === $intent && !$this->changes->mayApprove($item, $revision)) {
                        throw new AccessDeniedHttpException($this->translator->trans('You may not review these changes.', [], 'quire-admin'));
                    }

                    $this->pendingWriter->review($revision->id, $expected, Verdict::from($intent), $actor, '' === $message ? null : $message);
                    $flash->add('success', $this->translator->trans('review.done.'.$intent, [], 'quire-admin'));
                    break;
                case 'publish':
                    $can = $this->changes->canPublish($item, $revision);

                    if (true !== $can) {
                        throw new AccessDeniedHttpException($can);
                    }

                    try {
                        $note = $this->publicNote($request);
                    } catch (InvalidContentException $e) {
                        // Said at the field, with what was written kept: nothing is published
                        return $this->changesPage($definition, $item, $revision, Response::HTTP_UNPROCESSABLE_ENTITY, errors: $e->violations);
                    }

                    $this->writer->publishPendingRevision($revision->id, $expected, $actor, $note);
                    $flash->add('success', $this->translator->trans('The changes are published.', [], 'quire-admin'));

                    return $this->toEditor($definition, $item);
                case 'discard':
                    if (!$this->changes->mayDiscard($item, $revision)) {
                        throw new AccessDeniedHttpException($this->translator->trans('Only their author, or someone who may publish, discards changes.', [], 'quire-admin'));
                    }

                    $this->pendingWriter->discard($revision->id, $actor);
                    $flash->add('success', $this->translator->trans('The changes are discarded.', [], 'quire-admin'));

                    return $this->toEditor($definition, $item);
                default:
                    throw new NotFoundHttpException(\sprintf('Unknown action "%s".', $intent));
            }
        } catch (PendingRevisionConflictException) {
            $flash->add('error', $this->translator->trans('The changes were saved again while you looked at them. Here they are as they are now.', [], 'quire-admin'));
        } catch (MergeConflictException $e) {
            return $this->changesPage($definition, $item, $revision, Response::HTTP_CONFLICT, $e->conflicts);
        } catch (InvalidContentException $e) {
            $flash->add('error', implode(' ', $e->violations));
        } catch (ContentOperationCancelledException|AccessDeniedHttpException $e) {
            $flash->add('error', $e->getMessage());
        }

        return new RedirectResponse($this->urls->generate('quire_admin_content_changes', ['type' => $definition->id, 'id' => $item->id, 'pending' => $revision->id]), Response::HTTP_SEE_OTHER);
    }

    /**
     * Comments on changes: a new thread (pointing at text when it quotes some), a reply, or a thread
     * resolved or opened again; then back to the page it came from.
     */
    public function comment(Request $request, string $type, string $id, string $pending): RedirectResponse
    {
        $definition = $this->type($type);
        $item = $this->item($definition, $id);
        $revision = $this->pendingRevision($item, $pending);
        $this->assertToken($request);
        $changes = ['content' => $item->id, 'pending_revision' => $revision->id];
        $comment = $request->request->getString('comment');
        $line = $request->request->getInt('line');
        $quote = trim($request->request->getString('quote'));
        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);

        try {
            match ($request->request->getString('intent')) {
                'resolve', 'reopen' => $this->actions->run('content.resolve_comment', [...$changes, 'comment' => $comment, 'reopen' => 'reopen' === $request->request->getString('intent') ? true : null]),
                default => $this->actions->run('content.comment_changes', [
                    ...$changes,
                    'message' => trim($request->request->getString('message')),
                    'reply_to' => '' === $comment ? null : $comment,
                    'quote' => '' === $quote ? null : $quote,
                    'property' => '' === $quote ? null : ('' === $request->request->getString('property') ? 'body' : $request->request->getString('property')),
                    'line' => '' === $quote || $line < 1 ? null : $line,
                ]),
            };
        } catch (ActionDeniedException $e) {
            throw new AccessDeniedHttpException($e->getMessage(), $e);
        } catch (InvalidArgumentsException|InvalidContentException $e) {
            $session->getFlashBag()->add('error', $this->translator->trans('The comment wasn\'t saved: {problem}', ['problem' => $e instanceof InvalidContentException ? implode(' ', $e->violations) : implode(' ', $e->errors)], 'quire-admin'));
        }

        $back = $request->request->getString('back');
        $admin = rtrim($this->urls->generate('quire_admin_dashboard'), '/');

        return new RedirectResponse(str_starts_with($back, $admin.'/') && !str_starts_with($back, '//') ? $back : $this->urls->generate('quire_admin_content_changes', ['type' => $definition->id, 'id' => $item->id, 'pending' => $revision->id]), Response::HTTP_SEE_OTHER);
    }

    public function history(string $type, string $id): Response
    {
        $definition = $this->type($type);
        $item = $this->item($definition, $id);
        $revisions = $this->revisions->forContent($item->id);
        $entries = [];

        foreach ($revisions as $index => $revision) {
            $previous = $revisions[$index + 1] ?? null;
            $entries[] = [
                'revision' => $revision,
                'diff' => null === $previous ? null : $this->diffView($definition, Diff::between(Snapshot::of($previous), Snapshot::of($revision))),
                'current' => 0 === $index,
            ];
        }

        return new Response($this->twig->render('@quire_admin/content/history.html.twig', [
            'type' => $definition,
            'item' => $item,
            'entries' => $entries,
            'names' => $this->changes->names([...array_map(static fn (Revision $revision): ?string => $revision->authorId, $revisions), ...array_map(static fn (Revision $revision): ?string => $revision->approvedBy, $revisions)]),
            'changes' => $this->changes->applies($item),
            // A restore replaces the user's changes rather than adding a second set
            'own' => $this->changes->applies($item) ? $this->changes->own($item) : null,
            'timezone' => $this->settings->getString('site.timezone'),
        ]));
    }

    public function restore(Request $request, string $type, string $id): RedirectResponse
    {
        $definition = $this->type($type);
        $item = $this->item($definition, $id);
        $this->assertToken($request);
        $revision = $this->revisions->find($request->request->getString('revision'));
        $flash = $this->flash($request);

        if (!$revision instanceof Revision || $revision->contentId !== $item->id) {
            throw new NotFoundHttpException('The item has no such revision.');
        }

        // The item's version, and the user's changes, as the history page showed them
        $seen = $request->request->getInt('version', $item->version);
        $sent = $request->request->getString('pending_version');
        $message = $this->translator->trans('Restore the version of {date}', ['date' => $revision->createdAt->setTimezone($this->timezone())->format('Y-m-d H:i')], 'quire-admin');

        // Restoring changes the item: theirs to change, as the editor asks (rules decide on it too)
        if (!$this->lists->mayEdit($definition, $item)) {
            throw new AccessDeniedHttpException(\sprintf('You may not edit this %s.', strtolower($definition->label)));
        }

        // Restored straight into the item, it changes what visitors see or will see: as saving does
        if (!$this->changes->applies($item) && !$this->changes->maySave($item)) {
            throw MissingAbilityException::of(ContentLists::ability($this->types->get($item->type), 'publish'), $this->translator->trans('Publishing takes the right to publish; ask someone who has it.', [], 'quire-admin'));
        }

        $gone = $this->files->gone($revision);

        try {
            if ($this->changes->applies($item)) {
                // A published item: the old version becomes the user's changes, to look at and publish.
                $own = $this->changes->own($item);

                if ($own instanceof PendingRevision) {
                    $this->pendingWriter->restoreRevision($own->id, ctype_digit($sent) ? (int) $sent : 0, $revision->id, $message);
                    $flash->add('success', $this->translator->trans('Your changes are the old version now. Publish them to restore it.', [], 'quire-admin'));
                } else {
                    $this->pendingWriter->create($item->id, $this->users->get()?->id, $message, $revision->id, baseVersion: $seen);
                    $flash->add('success', $this->translator->trans('The old version is in your changes now. Publish them to restore it.', [], 'quire-admin'));
                }
            } else {
                $this->writer->restoreRevision($item->id, $revision->id, $seen, $this->users->get()?->id);
                $flash->add('success', $this->translator->trans('The old version is restored.', [], 'quire-admin'));
            }

            foreach ($gone as $label) {
                $flash->add('warning', $this->translator->trans('The file in “{field}” was deleted, so it\'s empty.', ['field' => $label], 'quire-admin'));
            }
        } catch (PendingRevisionConflictException) {
            $flash->add('error', $this->translator->trans('Your changes were saved while you looked at the history, e.g. in another tab. Look at them, then try again.', [], 'quire-admin'));
        } catch (ContentConflictException) {
            $flash->add('error', $this->translator->trans('The item was saved while you looked at its history. Try again.', [], 'quire-admin'));
        } catch (InvalidContentException $e) {
            $flash->add('error', implode(' ', $e->violations));
        } catch (ContentOperationCancelledException $e) {
            $flash->add('error', $e->getMessage());
        }

        return $this->toEditor($definition, $item);
    }

    /**
     * Saves the address and place of a published item, which aren't part of its changes: they change
     * it right away, so they take the right to publish.
     */
    public function place(Request $request, string $type, string $id): RedirectResponse
    {
        $definition = $this->type($type);
        $item = $this->item($definition, $id);
        $this->assertToken($request);
        $flash = $this->flash($request);

        if (!$this->changes->mayPublish($item)) {
            throw MissingAbilityException::of(ContentLists::ability($this->types->get($item->type), 'publish'), $this->translator->trans('Publishing takes the right to publish; ask someone who has it.', [], 'quire-admin'));
        }

        $input = $request->request;
        $command = new UpdateContent($item->id, $input->getInt('version', $item->version), actorId: $this->users->get()?->id);
        $slug = trim($input->getString('slug'));

        if ('' !== $slug && $slug !== $item->slug) {
            $command = $command->slug($slug);
        }

        $author = '' === $input->getString('author_id') ? null : $input->getString('author_id');
        $parent = '' === $input->getString('parent_id') ? null : $input->getString('parent_id');

        if ($definition->has('author') && $input->has('author_id') && $author !== $item->authorId) {
            $command = $command->author($author);
        }

        if ($definition->has('hierarchical')) {
            if ($parent !== $item->parentId) {
                $command = $command->parent($parent);
            }

            if (1 === preg_match('/^\d+$/', $input->getString('position')) && (int) $input->getString('position') !== $item->position) {
                $command = $command->position((int) $input->getString('position'));
            }
        }

        // A box, sent only when ticked; the type's default is kept as null
        $hasPage = $input->has('has_page') === $definition->pages ? null : $input->has('has_page');

        if ($input->has('has_page_shown') && $hasPage !== $item->hasPage) {
            $command = $command->hasPage($hasPage);
        }

        try {
            if (!$command->isEmpty()) {
                $this->writer->update($command);
            }

            $flash->add('success', $this->translator->trans('Saved.', [], 'quire-admin'));
        } catch (ContentConflictException) {
            $flash->add('error', $this->translator->trans('The item was saved while you edited it. Check its address and place, and save again.', [], 'quire-admin'));
        } catch (InvalidContentException $e) {
            $flash->add('error', implode(' ', $e->violations));
        } catch (ContentOperationCancelledException $e) {
            $flash->add('error', $e->getMessage());
        }

        return $this->toEditor($definition, $item);
    }

    /**
     * What readers are told about the changes, from the publish popover: nothing, or an update or a
     * correction with its note (the editor's "Publish changes" asks the same).
     *
     * @throws InvalidContentException when a kind is chosen without a note, or the note is too long
     */
    private function publicNote(Request $request): ?PublicNote
    {
        $kind = PublicChangeKind::tryFrom($request->request->getString('public_kind'));

        return null === $kind ? null : new PublicNote($kind, $request->request->getString('public_note'));
    }

    /**
     * @param array<string, string>|null $conflicts
     * @param array<string, string>      $errors
     */
    private function changesPage(ContentTypeDefinition $type, Content $item, PendingRevision $revision, int $status = Response::HTTP_OK, ?array $conflicts = null, array $errors = []): Response
    {
        $reviews = $this->pending->reviews($revision->id);
        $merge = $this->pending->merge($revision, $item);
        $threads = $this->comments->threads($revision);
        $diff = $revision->diff();
        $checks = $this->checker->check($this->pending->preview($revision));
        // Findings that the live item has too aren't the changes' doing.
        $live = array_map(static fn (CheckResult $result): string => $result->check.'|'.$result->finding->message, $this->checker->check($item)->results);
        $found = [];
        $toCheck = 0;

        foreach ($checks->results as $result) {
            $isLive = \in_array($result->check.'|'.$result->finding->message, $live, true);
            $found[$result->check][] = ['result' => $result, 'live' => $isLive];
            $toCheck += $isLive ? 0 : 1;
        }

        $conversation = [];

        foreach ($reviews as $review) {
            $conversation[] = ['kind' => 'review', 'at' => $review->createdAt, 'author' => $review->reviewerId, 'verdict' => $review->verdict->value, 'body' => $review->message, 'thread' => null];
        }

        foreach ($threads as $thread) {
            $conversation[] = ['kind' => 'thread', 'at' => $thread->comment->createdAt, 'author' => $thread->comment->authorId, 'verdict' => null, 'body' => $thread->comment->body, 'thread' => $thread];
        }

        usort($conversation, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
        $people = [$revision->authorId, $revision->scheduledBy, ...array_map(static fn (Review $review): ?string => $review->reviewerId, $reviews)];

        foreach ($threads as $thread) {
            foreach ([$thread->comment, ...$thread->replies] as $comment) {
                $people[] = $comment->authorId;
            }
        }

        return new Response($this->twig->render('@quire_admin/content/changes.html.twig', [
            'rows' => SideBySide::rows($diff->bodyLines),
            'conversation' => $conversation,
            'check_list' => array_values(array_filter(array_map(fn (array $check): ?array => null === $check['level'] ? null : ['id' => $check['id'], 'label' => $this->labels->owned($check['label'], $check['owner']), 'found' => $found[$check['id']] ?? []], $this->checker->checks($type->id)))),
            'to_check' => $toCheck,
            'live_at' => $item->publishedAt ?? $item->updatedAt,
            'type' => $type,
            'item' => $item,
            'pending' => $revision,
            'state' => $this->changes->stateLabel($revision->state),
            'diff' => $this->diffView($type, $revision->diff()),
            'conflicts' => $conflicts ?? ($merge->isClean() ? [] : $merge->conflicts),
            'checks' => $checks,
            'reviews' => $reviews,
            'names' => $this->changes->names($people),
            'own' => $this->changes->isOwn($revision),
            'may_review' => $this->changes->mayReview($item),
            'may_approve' => $this->changes->mayApprove($item, $revision),
            'can_publish' => $this->changes->canPublish($item, $revision),
            'may_discard' => $this->changes->mayDiscard($item, $revision),
            'timezone' => $this->settings->getString('site.timezone'),
            'errors' => $errors,
        ]), $status);
    }

    /**
     * A diff as the page shows it: the changed properties, then the text's lines, with only a few
     * unchanged lines around each change.
     *
     * @return DiffView
     */
    private function diffView(ContentTypeDefinition $type, Diff $diff): array
    {
        $properties = [];

        foreach ($diff->changes as $name => $change) {
            if ('body' !== $name) {
                $field = str_starts_with($name, 'fields.') ? $type->field(substr($name, 7)) : null;
                $properties[] = [
                    'name' => $field->label ?? (str_starts_with($name, 'fields.') ? substr($name, 7) : $this->translator->trans(['title' => 'Title', 'excerpt' => 'Excerpt', 'body_format' => 'Text format'][$name] ?? $name, [], 'quire-admin')),
                    'old' => $this->text($change['old'] ?? null),
                    'new' => $this->text($change['new'] ?? null),
                ];
            }
        }

        $lines = $diff->bodyLines;
        $near = [];

        foreach ($lines as $index => $line) {
            if (DiffLine::SAME !== $line->operation) {
                foreach (range(max(0, $index - self::CONTEXT), min(\count($lines) - 1, $index + self::CONTEXT)) as $shown) {
                    $near[$shown] = true;
                }
            }
        }

        $view = [];
        $skipped = 0;

        foreach ($lines as $index => $line) {
            if (!isset($near[$index])) {
                ++$skipped;

                continue;
            }

            if ($skipped > 0) {
                $view[] = ['operation' => 'skip', 'count' => $skipped];
                $skipped = 0;
            }

            $view[] = ['operation' => $line->operation, 'text' => $line->text, 'old' => $line->oldNumber, 'new' => $line->newNumber];
        }

        if ($skipped > 0 && [] !== $view) {
            $view[] = ['operation' => 'skip', 'count' => $skipped];
        }

        return ['properties' => $properties, 'lines' => $view];
    }

    private function text(mixed $value): string
    {
        return match (true) {
            null === $value, '' === $value => '—',
            \is_bool($value) => $value ? '✓' : '✗',
            \is_scalar($value) => (string) $value,
            default => (string) json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
        };
    }

    private function pendingRevision(Content $item, string $id): PendingRevision
    {
        try {
            $pending = $this->pending->get($id);
        } catch (ContentNotFoundException) {
            throw new NotFoundHttpException($this->translator->trans('These changes are no longer pending: they were published or discarded.', [], 'quire-admin'));
        }

        if ($pending->contentId !== $item->id) {
            throw new NotFoundHttpException('These changes are to another item.');
        }

        return $pending;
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

        return $item;
    }

    private function toEditor(ContentTypeDefinition $type, Content $item): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate('quire_admin_content_edit', ['type' => $type->id, 'id' => $item->id]), Response::HTTP_SEE_OTHER);
    }

    private function flash(Request $request): \Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface
    {
        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);

        return $session->getFlashBag();
    }

    private function timezone(): \DateTimeZone
    {
        try {
            return new \DateTimeZone($this->settings->getString('site.timezone'));
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }

    private function assertToken(Request $request): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken(ContentEditController::CSRF_TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form expired. Reload the page and try again.');
        }
    }
}
