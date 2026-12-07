<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Http;

use Quire\Storage\ObjectStore;
use Quire\Storage\StoredObject;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sends a stored file the way an uploaded file must be sent: never shown as a page of the site.
 *
 * @internal
 */
final readonly class Delivery
{
    public function __construct(
        private ObjectStore $objects,
    ) {
    }

    /**
     * @param bool $inline Whether a browser may show it (images in the admin); otherwise it's downloaded
     */
    public function send(StoredObject $object, string $name, bool $inline = false): StreamedResponse
    {
        $stream = $this->objects->read($object);
        $fallback = (string) preg_replace('/[^\x20-\x7E]|[%"\\\\\/]/', '_', $name);

        return new StreamedResponse(static function () use ($stream): void {
            if (\is_resource($stream)) {
                fpassthru($stream);
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $object->mimeType,
            'Content-Length' => (string) $object->size,
            // Downloaded, never opened as a page of the site: a PDF with scripts runs in a reader, not here
            'Content-Disposition' => HeaderUtils::makeDisposition($inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT, $name, '' === $fallback ? 'file' : $fallback),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
            // Who may have it can change: never kept by a shared cache
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
