<?php

declare(strict_types=1);

namespace Quire\Permission;

/**
 * One thing that decides whether someone has an ability, as facts: for interfaces that say it in the
 * reader's language, with names. {@see AccessExplanation::$reasons} says the same in English, with IDs.
 *
 * @api
 */
final readonly class AccessCause
{
    /**
     * @param list<string> $roles The roles it's about, by name: one that has it, or all that don't
     * @param string|null  $owner Who declared the rule: an extension's or theme's ID, "core" or "site"
     * @param string|null  $rule  The rule's class
     */
    public function __construct(
        public AccessCauseKind $kind,
        public array $roles = [],
        public ?string $owner = null,
        public ?string $rule = null,
    ) {
    }
}
