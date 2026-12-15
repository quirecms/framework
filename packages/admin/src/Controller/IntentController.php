<?php

declare(strict_types=1);

namespace Quire\Admin\Controller;

use Quire\Action\Actions;
use Quire\Action\Exception\ActionDeniedException;
use Quire\Action\Exception\InvalidArgumentsException;
use Quire\Admin\Intent\Finder;
use Quire\Admin\Intent\IntentParser;
use Quire\Admin\Site\LoweringQuestion;
use Quire\Admin\Site\SettingHomes;
use Quire\Admin\Site\SettingsForm;
use Quire\Audit\AuditEntry;
use Quire\Audit\AuditLog;
use Quire\Audit\AuditUndo;
use Quire\Settings\SettingsSchema;
use Quire\Translation\Labels;
use Quire\User\Security\Confirmation;
use Quire\User\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The intent bar: what the words ask to do, with its plan, and what they name. A page of its own
 * without JavaScript; with it, the bar asks for the results only, as the person types.
 *
 * @internal
 */
final readonly class IntentController
{
    private const string CSRF_TOKEN = 'quire_admin_intent';

    public function __construct(
        private IntentParser $parser,
        private Finder $finder,
        private Actions $actions,
        private CsrfTokenManagerInterface $csrf,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private Environment $twig,
        private LoweringQuestion $lowering,
        private AuditLog $log,
        private AuditUndo $undo,
        private SettingsSchema $schema,
        private SettingsForm $settingsForm,
        private SettingHomes $homes,
        private Security $security,
        private Labels $labels,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $words = mb_substr(trim($request->query->getString('q')), 0, 300);
        $variables = ['q' => $words, 'intent' => '' === $words ? null : $this->parser->parse($words), 'found' => $this->finder->find($words)];

        return new Response($this->twig->render('fetch' === $request->headers->get('X-Quire-Request') ? '@quire_admin/intent/_results.html.twig' : '@quire_admin/intent/index.html.twig', $variables));
    }

    /**
     * Does what the words ask, as they're understood now.
     */
    public function do(Request $request): Response
    {
        if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form expired. Reload the page and try again.');
        }

        $words = trim($request->request->getString('q'));
        $intent = $this->parser->parse($words);
        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);

        // Changes to who may do what, or new code: confirmed first, then back to try again
        if ($intent instanceof \Quire\Admin\Intent\Intent && Confirmation::REFUSAL === $intent->denied) {
            return new RedirectResponse($this->urls->generate('quire_admin_confirm', ['back' => $this->urls->generate('quire_admin_find', ['q' => $words])]), Response::HTTP_SEE_OTHER);
        }

        if (!$intent instanceof \Quire\Admin\Intent\Intent || null !== $intent->denied) {
            $session->getFlashBag()->add('error', $intent->denied ?? $this->translator->trans('That isn’t something the admin understands yet.', [], 'quire-admin'));

            return new RedirectResponse($this->urls->generate('quire_admin_find', ['q' => $words]), Response::HTTP_SEE_OTHER);
        }

        if ('setting.set' === $intent->action && \is_string($key = $intent->arguments['setting'] ?? null)) {
            $question = $this->lowering->ask($request, [$key => $intent->arguments['value'] ?? null], $this->urls->generate('quire_admin_find', ['q' => $words]));

            if ($question instanceof Response) {
                return $question;
            }
        }

        try {
            $this->actions->run($intent->action, $intent->arguments);
            $done = $this->translator->trans('Done: {what}', ['what' => implode(' ', $intent->steps)], 'quire-admin');
            $changed = 'setting.set' === $intent->action && \is_string($key = $intent->arguments['setting'] ?? null) ? $this->changed($key) : null;
            $changed instanceof AuditEntry ? $this->offerUndo($request, $changed, $done) : $session->getFlashBag()->add('success', $done);
        } catch (ActionDeniedException $e) {
            throw new AccessDeniedHttpException($e->getMessage(), $e);
        } catch (InvalidArgumentsException $e) {
            $session->getFlashBag()->add('error', implode(' ', $e->errors));
        } catch (\RuntimeException|\InvalidArgumentException|\LogicException $e) {
            $session->getFlashBag()->add('error', $e->getMessage());
        }

        return new RedirectResponse($intent->change ?? $this->urls->generate('quire_admin_dashboard'), Response::HTTP_SEE_OTHER);
    }

    /**
     * Takes back a setting just changed from the bar, or by its undo: only the person's own change, while it's still
     * the latest about the setting and the value it had may be set again. Undoing it is changing the setting, so it
     * takes what that takes. Then back to the setting, with an undo of the undo.
     */
    public function undo(Request $request): Response
    {
        if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form expired. Reload the page and try again.');
        }

        $entry = $this->log->get($request->request->getString('entry'));
        $user = $this->security->getUser();

        if (!$entry instanceof AuditEntry || 'setting.changed' !== $entry->action || null === $entry->subjectId || !$this->schema->has($entry->subjectId)
            || !$user instanceof User || $user->id !== $entry->actorId) {
            throw new AccessDeniedHttpException('Only your own change of a setting, from the bar, is undone here.');
        }

        $definition = $this->schema->get($entry->subjectId);
        $home = $this->homes->url($definition);
        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);
        $plan = $this->undo->plan($entry);

        if (!$plan instanceof \Quire\Audit\UndoPlan) {
            $session->getFlashBag()->add('error', $this->translator->trans('It couldn’t be undone: {problem}', ['problem' => $this->translator->trans('it was changed again since.', [], 'quire-admin')], 'quire-admin'));

            return new RedirectResponse($home, Response::HTTP_SEE_OTHER);
        }

        // Undoing that it keeps more is keeping less
        $question = $this->lowering->ask($request, [$definition->key => $plan->arguments['value'] ?? null], $home);

        if ($question instanceof Response) {
            return $question;
        }

        try {
            $this->undo->undo($entry);
        } catch (ActionDeniedException $e) {
            throw new AccessDeniedHttpException($e->getMessage(), $e);
        } catch (InvalidArgumentsException $e) {
            $session->getFlashBag()->add('error', implode(' ', $e->errors));

            return new RedirectResponse($home, Response::HTTP_SEE_OTHER);
        }

        // Undoing an undo puts it back as it was, never "Undone: Undone:"
        $again = 'back' === $request->request->getString('then');
        $what = $this->translator->trans('{setting}: {from} → {to}.', ['setting' => $this->labels->setting($definition), 'from' => $this->settingsForm->shown($definition, $entry->details['to'] ?? null, short: true), 'to' => $this->settingsForm->shown($definition, $entry->details['from'] ?? null, short: true)], 'quire-admin');
        $said = $this->translator->trans($again ? 'Back as it was: {what}' : 'Undone: {what}', ['what' => $what], 'quire-admin');
        $changed = $this->changed($definition->key);
        $changed instanceof AuditEntry ? $this->offerUndo($request, $changed, $said, $again ? 'undo' : 'back') : $session->getFlashBag()->add('success', $said);

        return new RedirectResponse($home, Response::HTTP_SEE_OTHER);
    }

    /**
     * The audit log's entry of the change just made to the setting, or null when none was recorded.
     */
    private function changed(string $key): ?AuditEntry
    {
        return array_find(array_reverse($this->log->recordedNow()), static fn (AuditEntry $entry): bool => 'setting.changed' === $entry->action && $key === $entry->subjectId);
    }

    /**
     * What was done, with its undo, on the next page.
     *
     * @param 'undo'|'back' $then What undoing it says it does
     */
    private function offerUndo(Request $request, AuditEntry $entry, string $done, string $then = 'undo'): void
    {
        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);
        // The value's ID goes with the notice: a redirect followed by fetch, as Turbo does, loses the URL's fragment
        $session->getFlashBag()->add('undo', ['text' => $done, 'entry' => $entry->id, 'then' => $then, 'value' => null === $entry->subjectId ? null : SettingHomes::anchor($entry->subjectId)]);
    }
}
