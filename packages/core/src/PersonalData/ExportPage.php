<?php

declare(strict_types=1);

namespace Quire\PersonalData;

/**
 * One page of an exporter's data.
 *
 * @experimental Until two packages besides core take part
 */
final readonly class ExportPage
{
    /**
     * @param list<ExportGroup> $groups
     * @param bool              $done   Whether this is the last page
     */
    public function __construct(
        public array $groups,
        public bool $done = true,
    ) {
    }
}
