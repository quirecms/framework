<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Http;

use Quire\Media\Internal\Library\BrowseRule;
use Quire\Media\Internal\Library\Library;
use Quire\Media\Internal\Library\LibraryFile;
use Quire\Media\Internal\Library\LibraryFiles;
use Quire\Storage\ObjectStore;
use Quire\Storage\StoredObject;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * A file of the library, downloaded in the admin: also one on the private disk, which has no address of its
 * own and may be used by no item yet. For those who may browse the library; one in the trash only for those
 * who manage it. Anything else, e.g. a file that's only on an item, is "not found", whether it exists or not.
 *
 * @internal
 */
final readonly class LibraryFileController
{
    public const string ROUTE = 'quire_media_library_file';

    public function __construct(
        private AuthorizationCheckerInterface $authorization,
        private LibraryFiles $files,
        private ObjectStore $objects,
        private Delivery $delivery,
    ) {
    }

    public function __invoke(string $id): StreamedResponse
    {
        $file = $this->authorization->isGranted(BrowseRule::ABILITY) ? $this->files->find($id) : null;
        $object = $file instanceof LibraryFile && (!$file->isTrashed() || $this->authorization->isGranted(Library::ABILITY)) ? $this->objects->find($file->id) : null;

        if (!$file instanceof LibraryFile || !$object instanceof StoredObject) {
            throw new NotFoundHttpException('No such file, or not for this user.');
        }

        return $this->delivery->send($object, $file->name);
    }
}
