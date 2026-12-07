<?php

declare(strict_types=1);

namespace Quire\PersonalData;

/**
 * Data of one kind, e.g. "Profile" or "Sign-ins": rows of named values.
 *
 * @experimental Until two packages besides core take part
 */
final readonly class ExportGroup
{
    /**
     * @param list<array<string, string|int|float|bool|null>> $items
     */
    public function __construct(
        public string $label,
        public array $items,
    ) {
    }
}
