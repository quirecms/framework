<?php

declare(strict_types=1);

namespace Quire\PersonalData;

/**
 * What one call of an eraser did.
 *
 * @experimental Until two packages besides core take part
 */
final readonly class ErasePage
{
    /**
     * @param int          $removed    Rows (or values) erased
     * @param int          $retained   Rows kept, with the reasons
     * @param list<string> $reasons    Why anything was kept, for the person, e.g. "Invoices are kept 10 years by law."
     *                                 Saved with the request and translated when it's shown, in the extension's domain: when you
     *                                 change the text, keep the old one among your translations
     * @param bool         $done       Whether there's nothing left to erase
     * @param bool         $needsAdmin Whether an admin must act on what was kept (the request stays open for them)
     */
    public function __construct(
        public int $removed,
        public int $retained = 0,
        public array $reasons = [],
        public bool $done = true,
        public bool $needsAdmin = false,
    ) {
    }
}
