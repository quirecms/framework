<?php

declare(strict_types=1);

namespace Quire\Extension\Boot;

use Symfony\Component\Config\Resource\SelfCheckingResourceInterface;

/**
 * Marks the cached container as stale when the enabled extensions in the database change.
 *
 * Symfony checks resources in debug mode only, so in development enabling or disabling an extension
 * rebuilds the container automatically on the next boot.
 *
 * @internal
 */
final class ExtensionStateResource implements SelfCheckingResourceInterface
{
    /**
     * The site's requirements the build was made with. Not promoted, so that a resource a version without
     * them stored (in the cache's metadata) is still read, with none, rather than failing every boot.
     *
     * @var list<string>
     */
    private array $required = [];

    /**
     * @param list<string> $required
     */
    public function __construct(
        private readonly string $hash,
        array $required = [],
    ) {
        $this->required = $required;
    }

    public function __toString(): string
    {
        return 'quire_extension_state';
    }

    public function isFresh(int $timestamp): bool
    {
        $current = CompileTimeState::read($this->required);

        // If the database is down now, keep the container rather than rebuild it without extensions.
        return !$current->available || $current->hash() === $this->hash;
    }
}
