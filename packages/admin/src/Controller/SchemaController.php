<?php

declare(strict_types=1);

namespace Quire\Admin\Controller;

use Quire\Admin\Schema\TypeForm;
use Quire\Admin\Security\ConfirmGuard;
use Quire\Extension\Rebuild\RebuildFailedException;
use Quire\Permission\Exception\MissingAbilityException;
use Quire\Schema\Internal\AdminLayer;
use Quire\Schema\Internal\ContentFieldsParticipant;
use Quire\Schema\Internal\ContentTypeKind;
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
 * The content types made in the admin: listing them, making and changing one, and removing a retired
 * field's values. Every change is applied as a new revision of the admin's schema (see
 * {@see SchemaRevisions}), which rebuilds the site; changes ask the person to confirm it's them first.
 *
 * @internal
 */
final readonly class SchemaController
{
    public const string ABILITY = 'quire.schema.manage';

    private const string CSRF_TOKEN = 'quire_admin_schema';

    /**
     * @param list<string> $problems Documents the build left out, and why
     */
    public function __construct(
        private SchemaRevisions $revisions,
        private ContentFieldsParticipant $fieldValues,
        private CurrentUser $user,
        private Security $security,
        private UrlGeneratorInterface $urls,
        private CsrfTokenManagerInterface $csrf,
        private TranslatorInterface $translator,
        private Environment $twig,
        private ConfirmGuard $confirmation,
        #[Autowire(param: Themes::PINNED_PARAMETER)]
        private bool $pinned,
        #[Autowire(param: AdminLayer::PROBLEMS_PARAMETER)]
        private array $problems,
    ) {
    }

    public function __invoke(): Response
    {
        $this->assertAllowed();
        [, $documents] = $this->revisions->head();
        $types = [];

        foreach ($documents as $document) {
            if (\is_array($document) && self::isType($document) && \is_string($document['name'] ?? null)) {
                $values = TypeForm::values($document);
                $types[] = $values + ['fields_in_use' => \count(array_filter($values['fields'], static fn (array $field): bool => !$field['retired']))];
            }
        }

        return new Response($this->twig->render('@quire_admin/schema/list.html.twig', [
            'types' => $types,
            'read_only' => $this->readOnly(),
            'moving' => $this->moving(),
            'problems' => $this->problems,
        ]));
    }

    /**
     * Making a type (no name) or changing one.
     */
    public function edit(Request $request, ?string $name = null): Response
    {
        $this->assertAllowed();
        [$head, $documents] = $this->revisions->head();
        $document = null === $name ? null : $this->document($documents, $name);

        if ($request->isMethod('GET')) {
            // Applying rebuilds the site: confirmed it's them before they start, so the form saves
            $confirm = null === $this->readOnly() ? $this->confirmation->required($request) : null;

            return $confirm ?? $this->form($document, TypeForm::values($document), $head, []);
        }

        $this->assertToken($request);
        $confirm = $this->confirmation->required($request, $this->editUrl($name));

        if ($confirm instanceof RedirectResponse) {
            return $confirm;
        }

        if (null !== $reason = $this->readOnly()) {
            throw new AccessDeniedHttpException($reason);
        }

        $changed = TypeForm::document($request->request->all(), $document);
        $base = $request->request->getString('base');
        $all = null === $document ? [...$documents, $changed] : array_map(static fn (mixed $other): mixed => self::isType($other, $name) ? $changed : $other, $documents);

        try {
            $this->revisions->apply($all, '' === $base ? null : $base, $this->user->get()?->id, null === $document ? 'Content type made in the admin' : 'Content type changed in the admin', static function (string $progress): void {
            });
        } catch (SchemaChangeRefusedException $e) {
            return $this->form($document, TypeForm::values($changed), '' === $base ? null : $base, $e->problems, Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (RebuildFailedException $e) {
            return $this->form($document, TypeForm::values($changed), '' === $base ? null : $base, [$this->translator->trans('The site couldn\'t be rebuilt with the change, so it wasn\'t made: {reason}', ['reason' => $e->getMessage()], 'quire-admin')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->flash($request, 'success', $this->translator->trans('The content type “{name}” is saved. Renamed fields keep their values, which move in the background.', ['name' => $changed['name']], 'quire-admin'));

        return new RedirectResponse($this->urls->generate('quire_admin_schema'), Response::HTTP_SEE_OTHER);
    }

    /**
     * Removing a retired field's values: what it deletes, to confirm by typing the field's name.
     */
    public function purge(Request $request, string $name, string $field): Response
    {
        $this->assertAllowed();
        [$head, $documents] = $this->revisions->head();
        $document = $this->document($documents, $name);
        $found = SchemaSteps::fieldsById($documents)[ContentTypeKind::NAME][$name][$field] ?? throw new NotFoundHttpException('No such field.');
        $confirm = $this->confirmation->required($request, $this->urls->generate('quire_admin_schema_purge', ['name' => $name, 'field' => $field]));

        if ($confirm instanceof RedirectResponse) {
            return $confirm;
        }

        $problem = match (true) {
            null !== $this->readOnly() => $this->readOnly(),
            !$found['retired'] => $this->translator->trans('Only a retired field\'s values can be removed. Retire it first, and save.', [], 'quire-admin'),
            [] !== $this->revisions->openSteps() => $this->translator->trans('Data is still moving for an earlier change. Try again once it has finished.', [], 'quire-admin'),
            default => null,
        };
        $page = fn (?string $error, int $status = Response::HTTP_OK): Response => new Response($this->twig->render('@quire_admin/schema/purge.html.twig', [
            'type' => TypeForm::values($document),
            'field' => ['id' => $field] + $found,
            // Rows holding its values, items, revisions and pending changes alike
            'rows' => $this->fieldValues->count(ContentTypeKind::NAME, $name, [$found['name'], ...$found['formerly']]),
            'base' => $head,
            'problem' => $problem,
            'error' => $error,
        ]), $status);

        if ($request->isMethod('GET') || null !== $problem) {
            return $page(null);
        }

        $this->assertToken($request);

        if ($found['name'] !== trim($request->request->getString('confirm'))) {
            return $page($this->translator->trans('Type the field\'s name to confirm that its values are deleted.', [], 'quire-admin'), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->revisions->purge(ContentTypeKind::NAME, $name, $field, $request->request->getString('base'), $this->user->get()?->id, 'Retired field\'s values removed in the admin', static function (string $progress): void {
            });
        } catch (SchemaChangeRefusedException $e) {
            return $page(implode(' ', $e->problems), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (RebuildFailedException $e) {
            return $page($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->flash($request, 'success', $this->translator->trans('The values of “{field}” are being removed, in the background.', ['field' => $found['name']], 'quire-admin'));

        return new RedirectResponse($this->urls->generate('quire_admin_schema'), Response::HTTP_SEE_OTHER);
    }

    /**
     * @param array<mixed>|null                                                                                                                  $document
     * @param array{name: string, existing: bool, label: string, plural: string, capabilities: list<string>, fields: list<array<string, mixed>>} $values
     * @param list<string>                                                                                                                       $errors
     */
    private function form(?array $document, array $values, ?string $base, array $errors, int $status = Response::HTTP_OK): Response
    {
        return new Response($this->twig->render('@quire_admin/schema/type.html.twig', [
            'new' => null === $document,
            'values' => $values,
            'blank_rows' => TypeForm::BLANK_ROWS,
            'field_types' => TypeForm::fieldTypes(),
            'options' => TypeForm::OPTIONS,
            'capabilities' => ContentTypeKind::CAPABILITIES,
            'base' => $base,
            'errors' => $errors,
            'read_only' => $this->readOnly(),
            'moving' => $this->moving(),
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
            if (self::isType($document, $name)) {
                \assert(\is_array($document));

                return $document;
            }
        }

        throw new NotFoundHttpException(\sprintf('No content type "%s" was made in the admin.', $name));
    }

    /**
     * Whether a document is a content type (of that name), not another kind's.
     */
    private static function isType(mixed $document, ?string $name = null): bool
    {
        return \is_array($document) && ContentTypeKind::NAME === ($document['kind'] ?? null) && (null === $name || ($document['name'] ?? null) === $name);
    }

    /**
     * Why the schema can't be changed here, or null when it can.
     */
    private function readOnly(): ?string
    {
        return $this->pinned
            ? $this->translator->trans('The site is pinned, so content types made in the admin aren\'t built and can\'t be changed here. Move them into the site\'s code, or stop pinning.', [], 'quire-admin')
            : null;
    }

    /**
     * Whether a change is still moving data: other changes wait for it.
     */
    private function moving(): bool
    {
        return [] !== $this->revisions->openSteps();
    }

    private function editUrl(?string $name): string
    {
        return null === $name ? $this->urls->generate('quire_admin_schema_new') : $this->urls->generate('quire_admin_schema_type', ['name' => $name]);
    }

    private function assertAllowed(): void
    {
        if (!$this->security->isGranted(self::ABILITY)) {
            throw MissingAbilityException::of(self::ABILITY, $this->translator->trans('Changing content types takes the right to do so.', [], 'quire-admin'));
        }
    }

    private function assertToken(Request $request): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form expired. Reload the page and try again.');
        }
    }

    private function flash(Request $request, string $type, string $message): void
    {
        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);
        $session->getFlashBag()->add($type, $message);
    }
}
