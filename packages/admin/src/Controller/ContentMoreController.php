<?php

declare(strict_types=1);

namespace Quire\Admin\Controller;

use Quire\Action\Actions;
use Quire\Action\Exception\ActionDeniedException;
use Quire\Action\Exception\InvalidArgumentsException;
use Quire\Audit\AuditEntry;
use Quire\Audit\AuditLog;
use Quire\Audit\AuditUndo;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Exception\ContentOperationCancelledException;
use Quire\Content\Exception\InvalidContentException;
use Quire\Content\Exception\TransitionNotAllowedException;
use Quire\Content\Revision\PendingRevisionRepository;
use Quire\Content\Status;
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

/**
 * The editor's "More…": taking an item off the site and duplicating it, each with an undo on the next
 * page, which takes back only the person's own action while nothing came after it.
 *
 * Each runs its action, which decides who may: hiding a menu item isn't the check.
 *
 * @internal
 */
final readonly class ContentMoreController
{
    /** What the editor's undo takes back: the person's own, from More… */
    private const array UNDONE_HERE = ['content.transitioned', 'content.duplicated'];

    public function __construct(
        private ContentRepository $content,
        private PendingRevisionRepository $pending,
        private Actions $actions,
        private AuditLog $log,
        private AuditUndo $undo,
        private CurrentUser $users,
        private CsrfTokenManagerInterface $csrf,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * Off the site: the item goes back to a draft, and the person's changes to it stay theirs.
     */
    public function unpublish(Request $request, string $type, string $id): RedirectResponse
    {
        $item = $this->item($request, $type, $id);

        try {
            $this->run('content.transition', ['content' => $item->id, 'transition' => Status::UNPUBLISH]);
        } catch (TransitionNotAllowedException|InvalidContentException|ContentOperationCancelledException $e) {
            $this->flash($request, 'error', $e instanceof InvalidContentException ? implode(' ', $e->violations) : $e->getMessage());

            return $this->editor($item);
        }

        $this->offerUndo($request, 'content.transitioned', $item->id, $this->translator->trans('{title} is taken off the site: only people who edit can see it.', ['title' => $item->title], 'quire-admin'));

        return $this->editor($item);
    }

    /**
     * A new draft of what the person sees, opened in the editor.
     */
    public function duplicate(Request $request, string $type, string $id): RedirectResponse
    {
        $item = $this->item($request, $type, $id);

        try {
            // Its title from what the editor shows: the person's own changes when they have some
            $user = $this->users->get();
            $title = ($user instanceof \Quire\User\User ? $this->pending->forContent($item->id, $user->id)[0] ?? null : (null))?->proposed->title ?? $item->title;
            $copy = $this->run('content.duplicate', ['content' => $item->id, 'title' => $this->translator->trans('{title} (copy)', ['title' => $title], 'quire-admin')]);
        } catch (InvalidContentException|ContentOperationCancelledException $e) {
            $this->flash($request, 'error', $e instanceof InvalidContentException ? implode(' ', $e->violations) : $e->getMessage());

            return $this->editor($item);
        }

        \assert($copy instanceof Content);
        $this->offerUndo($request, 'content.duplicated', $copy->id, $this->translator->trans('Duplicated: this is the copy.', [], 'quire-admin'));

        return $this->editor($copy);
    }

    /**
     * Takes back what the person just did from More…: only their own, while it's still the latest about the item.
     */
    public function undo(Request $request): RedirectResponse
    {
        $this->assertToken($request);
        $entry = $this->log->get($request->request->getString('entry'));
        $user = $this->users->get();

        if (!$entry instanceof AuditEntry || !\in_array($entry->action, self::UNDONE_HERE, true) || 'content' !== $entry->subjectType || !$user instanceof \Quire\User\User || $user->id !== $entry->actorId) {
            throw new AccessDeniedHttpException('Only what you just did from "More…" is undone here.');
        }

        // After a copy is taken back, the item it was made from; else the item itself
        $from = $entry->details['from'] ?? null;
        $back = $this->content->find('content.duplicated' === $entry->action && \is_string($from) ? $from : (string) $entry->subjectId);

        try {
            $this->undo->undo($entry);
            $this->flash($request, 'success', $this->translator->trans('{count, plural, one {Undone.} other {# undone.}}', ['count' => 1], 'quire-admin'));
        } catch (ActionDeniedException $e) {
            throw new AccessDeniedHttpException($e->getMessage(), $e);
        } catch (\LogicException|InvalidArgumentsException $e) {
            $this->flash($request, 'error', $this->translator->trans('It couldn’t be undone: {problem}', ['problem' => $e instanceof InvalidArgumentsException ? implode(' ', $e->errors) : $e->getMessage()], 'quire-admin'));
        }

        return !$back instanceof Content || $back->isTrashed()
            ? new RedirectResponse($this->urls->generate('quire_admin_dashboard'), Response::HTTP_SEE_OTHER)
            : $this->editor($back);
    }

    private function item(Request $request, string $type, string $id): Content
    {
        $this->assertToken($request);
        $item = $this->content->find($id);

        if (!$item instanceof Content || $item->type !== $type || $item->isTrashed()) {
            throw new NotFoundHttpException(\sprintf('There\'s no item with the ID "%s" here.', $id));
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function run(string $action, array $arguments): ?object
    {
        try {
            return $this->actions->run($action, $arguments);
        } catch (ActionDeniedException $e) {
            throw new AccessDeniedHttpException($e->getMessage(), $e);
        }
    }

    private function offerUndo(Request $request, string $action, string $id, string $done): void
    {
        $entry = array_find(array_reverse($this->log->recordedNow()), static fn (AuditEntry $entry): bool => $action === $entry->action && $id === $entry->subjectId);

        if (!$entry instanceof AuditEntry) {
            $this->flash($request, 'success', $done);

            return;
        }

        $this->flash($request, 'undo', ['text' => $done, 'entry' => $entry->id, 'then' => 'undo', 'route' => 'quire_admin_content_undo', 'token' => ContentEditController::CSRF_TOKEN]);
    }

    private function flash(Request $request, string $type, mixed $message): void
    {
        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);
        $session->getFlashBag()->add($type, $message);
    }

    private function editor(Content $item): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate('quire_admin_content_edit', ['type' => $item->type, 'id' => $item->id]), Response::HTTP_SEE_OTHER);
    }

    private function assertToken(Request $request): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken(ContentEditController::CSRF_TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form expired. Reload the page and try again.');
        }
    }
}
