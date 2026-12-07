<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Http;

use Quire\Media\Internal\FileAccess;
use Quire\Storage\ObjectStore;
use Quire\Storage\StoredObject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * An item's file, for those who may have it. Anyone else gets "not found", whether the file exists or not.
 *
 * @internal
 */
final readonly class DownloadController
{
    public const string ROUTE = 'quire_media_download';

    public function __construct(
        private FileAccess $access,
        private ObjectStore $objects,
        private Delivery $delivery,
    ) {
    }

    public function __invoke(Request $request, string $id, string $field): Response
    {
        $file = $this->access->file($id, $field, $request);
        $object = null === $file || !\is_string($file[2]['id'] ?? null) ? null : $this->objects->find($file[2]['id']);

        if (null === $file || !$object instanceof StoredObject) {
            throw new NotFoundHttpException('No such file, or not for this visitor.');
        }

        return $this->delivery->send($object, \is_string($file[2]['name'] ?? null) ? $file[2]['name'] : 'file');
    }
}
