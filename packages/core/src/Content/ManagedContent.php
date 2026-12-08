<?php

declare(strict_types=1);

namespace Quire\Content;

use Quire\Content\Exception\InvalidContentException;
use Quire\Content\Type\ContentTypeRegistry;

/**
 * Writes to managed content types ({@see \Quire\Extend\ContentType::managed()}): items only their own
 * extension's code writes, e.g. a sync. Anywhere else, the admin included, {@see ContentWriter} refuses
 * them, so a change made by hand is never silently overwritten by the next sync.
 *
 *     $this->managed->write('acme-docs', fn () => $this->writer->create(new CreateContent('doc', …)));
 *
 * It guards against mistakes, not against code: any code can name an extension.
 *
 * @api
 *
 * @experimental Until a second extension manages a type
 */
final class ManagedContent
{
    /** @var list<string> The extensions writing now, innermost last; each leaves when its writes end, thrown or not */
    private array $owners = [];

    private int $core = 0;

    public function __construct(
        private readonly ContentTypeRegistry $types,
    ) {
    }

    /**
     * Runs the writes, letting them change the managed types the extension registered.
     *
     * @template T
     *
     * @param string        $owner  The extension's ID, which registered the types
     * @param \Closure(): T $writes
     *
     * @return T
     */
    public function write(string $owner, \Closure $writes): mixed
    {
        $this->owners[] = $owner;

        try {
            return $writes();
        } finally {
            array_pop($this->owners);
        }
    }

    /**
     * Runs core's own upkeep of any type, e.g. publishing what's scheduled.
     *
     * @internal
     *
     * @template T
     *
     * @param \Closure(): T $writes
     *
     * @return T
     */
    public function asCore(\Closure $writes): mixed
    {
        ++$this->core;

        try {
            return $writes();
        } finally {
            --$this->core;
        }
    }

    /**
     * @internal
     *
     * @throws InvalidContentException when the type is managed and its extension isn't writing
     */
    public function assertWritable(string $type): void
    {
        if (!$this->types->has($type)) {
            return;
        }

        $definition = $this->types->get($type);

        if ($definition->managed && 0 === $this->core && !\in_array($definition->owner, $this->owners, true)) {
            throw InvalidContentException::single('type', \sprintf('%s are kept by "%s" and can\'t be changed here.', $definition->pluralLabel, $definition->owner));
        }
    }

    public function isManaged(string $type): bool
    {
        return $this->types->has($type) && $this->types->get($type)->managed;
    }
}
