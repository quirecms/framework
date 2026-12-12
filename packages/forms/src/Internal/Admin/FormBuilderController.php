<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Admin;

use Quire\Admin\Controller\SchemaController;
use Quire\Admin\Security\ConfirmGuard;
use Quire\Extension\Rebuild\RebuildFailedException;
use Quire\Forms\FieldPrivacy;
use Quire\Forms\Internal\FormKind;
use Quire\Forms\Internal\Submissions;
use Quire\Permission\Exception\MissingAbilityException;
use Quire\Schema\Internal\SchemaChangeRefusedException;
use Quire\Schema\Internal\SchemaRevisions;
use Quire\Schema\Internal\SchemaSteps;
use Quire\Theme\Themes;
use Quire\User\CurrentUser;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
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
 * Forms made in the admin: making and changing one, and removing a retired field's values. Like content
 * types, each change is a new revision of the admin's schema, which rebuilds the site, after the person
 * confirmed it's them; it takes the right to change the schema.
 *
 * @internal
 */
final readonly class FormBuilderController
{
    public const string ROUTE = 'quire_forms_builder';

    public const string CSRF_TOKEN = 'quire_forms_builder';

    public function __construct(
        private SchemaRevisions $revisions,
        private Submissions $submissions,
        private CurrentUser $user,
        private Security $security,
        private UrlGeneratorInterface $urls,
        private CsrfTokenManagerInterface $csrf,
        private TranslatorInterface $translator,
        private Environment $twig,
        private ConfirmGuard $confirmation,
        #[Autowire(param: Themes::PINNED_PARAMETER)]
        private bool $pinned,
    ) {
    }

    /**
     * Making a form (no name) or changing one.
     */
    public function edit(Request $request, ?string $name = null): Response
    {
        $this->assertAllowed();
        [$head, $documents] = $this->revisions->head();
        $document = null === $name ? null : $this->document($documents, $name);

        if ($request->isMethod('GET')) {
            $confirm = null === $this->readOnly() ? $this->confirmation->required($request) : null;

            return $confirm ?? $this->form($document, FormBuilderForm::values($document), $head, []);
        }

        $this->assertToken($request);
        $confirm = $this->confirmation->required($request, $this->editUrl($name));

        if ($confirm instanceof RedirectResponse) {
            return $confirm;
        }

        if (null !== $reason = $this->readOnly()) {
            throw new AccessDeniedHttpException($reason);
        }

        $changed = FormBuilderForm::document($request->request->all(), $document);
        $base = $request->request->getString('base');
        $base = '' === $base ? null : $base;
        // Who gets every submission by mail is a submissions right, not only a schema one
        if (($changed['notify'] ?? []) !== ($document['notify'] ?? []) && !$this->security->isGranted(SubmissionsController::ABILITY)) {
            return $this->form($document, FormBuilderForm::values($changed), $base, [$this->translator->trans('Changing who submissions are mailed to takes the right to see submissions.', [], 'quire-forms')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $all = null === $document ? [...$documents, $changed] : array_map(static fn (mixed $other): mixed => self::isForm($other, $name) ? $changed : $other, $documents);

        try {
            $this->revisions->apply($all, $base, $this->user->get()?->id, null === $document ? 'Form made in the admin' : 'Form changed in the admin', static function (string $progress): void {
            });
        } catch (SchemaChangeRefusedException $e) {
            return $this->form($document, FormBuilderForm::values($changed), $base, $e->problems, Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (RebuildFailedException $e) {
            return $this->form($document, FormBuilderForm::values($changed), $base, [$this->translator->trans('The site couldn\'t be rebuilt with the change, so it wasn\'t made: {reason}', ['reason' => $e->getMessage()], 'quire-forms')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->flash($request, $this->translator->trans('The form “{label}” is saved. Put it in a page with [[form name={name}]].', ['label' => $changed['label'], 'name' => $changed['name']], 'quire-forms'));

        return new RedirectResponse($this->urls->generate(SubmissionsController::ROUTE), Response::HTTP_SEE_OTHER);
    }

    /**
     * Removing a retired field's values from every submission of the form, to confirm by typing its name.
     */
    public function purge(Request $request, string $name, string $field): Response
    {
        $this->assertAllowed();
        [$head, $documents] = $this->revisions->head();
        $document = $this->document($documents, $name);
        $found = SchemaSteps::fieldsById($documents)[FormKind::NAME][$name][$field] ?? throw new NotFoundHttpException('No such field.');
        $confirm = $this->confirmation->required($request, $this->urls->generate(self::ROUTE.'_purge', ['name' => $name, 'field' => $field]));

        if ($confirm instanceof RedirectResponse) {
            return $confirm;
        }

        $problem = match (true) {
            null !== $this->readOnly() => $this->readOnly(),
            !$found['retired'] => $this->translator->trans('Only a retired field\'s values can be removed. Retire it first, and save.', [], 'quire-forms'),
            [] !== $this->revisions->openSteps() => $this->translator->trans('Data is still moving for an earlier change. Try again once it has finished.', [], 'quire-forms'),
            default => null,
        };
        $page = fn (?string $error, int $status = Response::HTTP_OK): Response => new Response($this->twig->render('@quire_forms/admin/purge.html.twig', [
            'form' => FormBuilderForm::values($document),
            'field' => ['id' => $field] + $found,
            'rows' => $this->submissions->holding($name, $field),
            'base' => $head,
            'problem' => $problem,
            'error' => $error,
        ]), $status);

        if ($request->isMethod('GET') || null !== $problem) {
            return $page(null);
        }

        $this->assertToken($request);

        if ($found['name'] !== trim($request->request->getString('confirm'))) {
            return $page($this->translator->trans('Type the field\'s name to confirm that its values are deleted.', [], 'quire-forms'), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->revisions->purge(FormKind::NAME, $name, $field, $request->request->getString('base'), $this->user->get()?->id, 'Retired form field\'s values removed in the admin', static function (string $progress): void {
            });
        } catch (SchemaChangeRefusedException $e) {
            return $page(implode(' ', $e->problems), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (RebuildFailedException $e) {
            return $page($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->flash($request, $this->translator->trans('The values of “{field}” are being removed, in the background.', ['field' => $found['name']], 'quire-forms'));

        return new RedirectResponse($this->urls->generate(SubmissionsController::ROUTE), Response::HTTP_SEE_OTHER);
    }

    /**
     * @param array<mixed>|null    $document
     * @param array<string, mixed> $values
     * @param list<string>         $errors
     */
    private function form(?array $document, array $values, ?string $base, array $errors, int $status = Response::HTTP_OK): Response
    {
        return new Response($this->twig->render('@quire_forms/admin/builder.html.twig', [
            'new' => null === $document,
            'values' => $values,
            'field_types' => FormKind::FIELD_TYPES,
            'categories' => FieldPrivacy::CATEGORIES,
            'blank_extra' => FormBuilderForm::BLANK,
            'base' => $base,
            'errors' => $errors,
            'read_only' => $this->readOnly(),
            'may_notify' => $this->security->isGranted(SubmissionsController::ABILITY),
            'moving' => [] !== $this->revisions->openSteps(),
        ]), $status);
    }

    /**
     * @param list<mixed> $documents
     *
     * @return array<mixed>
     */
    private function document(array $documents, string $name): array
    {
        foreach ($documents as $document) {
            if (self::isForm($document, $name)) {
                \assert(\is_array($document));

                return $document;
            }
        }

        throw new NotFoundHttpException(\sprintf('No form "%s" was made in the admin.', $name));
    }

    private static function isForm(mixed $document, ?string $name = null): bool
    {
        return \is_array($document) && FormKind::NAME === ($document['kind'] ?? null) && (null === $name || ($document['name'] ?? null) === $name);
    }

    private function readOnly(): ?string
    {
        return $this->pinned
            ? $this->translator->trans('The site is pinned, so forms made in the admin aren\'t built and can\'t be changed here. Move them into the site\'s code, or stop pinning.', [], 'quire-forms')
            : null;
    }

    private function editUrl(?string $name): string
    {
        return null === $name ? $this->urls->generate(self::ROUTE.'_new') : $this->urls->generate(self::ROUTE, ['name' => $name]);
    }

    private function assertAllowed(): void
    {
        if (!$this->security->isGranted(SchemaController::ABILITY)) {
            throw MissingAbilityException::of(SchemaController::ABILITY, $this->translator->trans('Making and changing forms takes the right to change the schema.', [], 'quire-forms'));
        }
    }

    private function assertToken(Request $request): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form expired. Reload the page and try again.');
        }
    }

    private function flash(Request $request, string $message): void
    {
        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);
        $session->getFlashBag()->add('success', $message);
    }
}
