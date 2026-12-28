<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Admin;

use Quire\Media\Internal\Library\Library;
use Quire\Media\Internal\Library\LibraryFile;
use Quire\Media\Internal\Library\LibraryFiles;
use Quire\Media\Internal\Library\Thumbnails;
use Quire\Media\Internal\UploadRefusedException;
use Quire\Permission\Access;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Takes the small version of an image that came to the library without one, e.g. from an item. The browser of
 * someone who manages the library makes it while they look at the grid.
 *
 * @internal
 */
final readonly class ThumbnailController
{
    public const string ROUTE = 'quire_media_library_thumbnail';

    public function __construct(
        private Thumbnails $thumbnails,
        private LibraryFiles $files,
        private Cards $cards,
        private Access $access,
        private CsrfTokenManagerInterface $csrf,
        private TranslatorInterface $translator,
    ) {
    }

    public function __invoke(Request $request, string $id): JsonResponse
    {
        $this->access->require(Library::ABILITY, $this->translator->trans('Managing the library takes the right to; ask an admin.', [], 'quire-media'));

        if (!$this->csrf->isTokenValid(new CsrfToken(LibraryController::CSRF_TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form expired. Reload the page and try again.');
        }

        $sent = $request->files->get('thumbnail');

        try {
            if (!$sent instanceof UploadedFile || !$this->thumbnails->give($id, $sent)) {
                return new JsonResponse(['picture' => null], Response::HTTP_CONFLICT);
            }
        } catch (UploadRefusedException $e) {
            return new JsonResponse(['message' => $this->translator->trans($e->getMessage(), $e->parameters, 'quire-media')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $file = $this->files->find($id);

        return new JsonResponse(['picture' => $file instanceof LibraryFile ? $this->cards->of([$id => $file], counted: false)[$id]['picture'] : null]);
    }
}
