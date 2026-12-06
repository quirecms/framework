<?php

declare(strict_types=1);

namespace Quire\PublicUrl;

/**
 * A page of the site that anyone may see, as a provider lists it: its path, relative to where Quire is
 * mounted, and when it last changed for readers, when that's known.
 *
 * @api
 */
final readonly class PublicUrl
{
    /**
     * @param string                  $path         e.g. "/newsletter"; "/" for the homepage. Characters outside
     *                                              RFC 3986's path characters are percent-encoded ("/%C3%A9t%C3%A9")
     * @param \DateTimeImmutable|null $lastModified The last change readers see, not every save; null when unknown
     */
    public function __construct(
        public string $path,
        public ?\DateTimeImmutable $lastModified = null,
    ) {
    }
}
