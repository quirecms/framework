<?php

declare(strict_types=1);

namespace Quire\Extension\State;

use Quire\Extension\Exception\ExtensionRequiredBySiteException;
use Quire\Extension\SiteRequirements;

/**
 * The enabled extensions with the site's requirements added ({@see SiteRequirements}): every reader of
 * the enabled extensions sees them enabled, and none of them can be disabled.
 *
 * @internal
 */
final readonly class SiteRequiredStateStore implements ExtensionStateStoreInterface
{
    /**
     * @param list<string> $required
     */
    public function __construct(
        private ExtensionStateStoreInterface $inner,
        private array $required,
    ) {
    }

    public function enabledIds(): array
    {
        return SiteRequirements::with($this->inner->enabledIds(), $this->required);
    }

    /** @return list<string> */
    public function requiredIds(): array
    {
        return $this->required;
    }

    public function readOnlyReason(): ?string
    {
        return $this->inner->readOnlyReason();
    }

    public function enable(array $ids): void
    {
        $this->inner->enable($ids);
    }

    /**
     * @throws ExtensionRequiredBySiteException
     */
    public function disable(array $ids): void
    {
        $required = array_values(array_intersect($ids, $this->required));

        if ([] !== $required) {
            throw new ExtensionRequiredBySiteException($required);
        }

        $this->inner->disable($ids);
    }
}
