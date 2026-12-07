<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Http;

use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Media\Internal\FileAccess;
use Quire\Media\Internal\Uploads;
use Quire\Storage\ObjectStore;
use Quire\Storage\StoredObject;
use Quire\User\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A file shown in the editor, uploaded or already used: for those who may edit the item it belongs to,
 * or who uploaded it themselves.
 *
 * @internal
 */
final readonly class PreviewController
{
    public const string ROUTE = 'quire_media_preview';

    public function __construct(
        private Uploads $uploads,
        private FileAccess $access,
        private ContentRepository $content,
        private ObjectStore $objects,
        private Delivery $delivery,
        private Security $security,
    ) {
    }

    public function __invoke(Request $request, string $id): Response
    {
        $itemId = $request->query->getString('item');
        $item = 1 === preg_match('/^[0-9a-f-]{36}$/', $itemId) ? $this->content->find($itemId) : null;
        $user = $this->security->getUser();
        $object = 1 === preg_match('/^[0-9a-f-]{36}$/', $id) ? $this->objects->find($id) : null;

        $allowed = $object instanceof StoredObject
            && ($item instanceof Content ? $this->access->mayEdit($item) : true)
            && $this->uploads->mayReference($id, $item?->id, $user instanceof User ? $user->id : null);

        if (!$allowed) {
            throw new NotFoundHttpException('No such file, or not for this user.');
        }

        // Images are shown in the editor; other files are downloaded
        return $this->delivery->send($object, 'preview', inline: str_starts_with($object->mimeType, 'image/'));
    }
}
