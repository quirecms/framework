<?php

declare(strict_types=1);

namespace Quire\Admin\Intent;

/**
 * What someone asked the intent bar to do, understood: an action of the catalogue with its arguments,
 * shown as its parts, what will happen, and the command that does the same.
 *
 * @internal
 */
final readonly class Intent
{
    /**
     * @param array<string, mixed>                              $arguments
     * @param list<array{label: string, kind: string}>          $parts       What was understood: the verb, the item, the time…
     * @param list<string>                                      $steps       What will happen, in order
     * @param string|null                                       $denied      Why the person can't, or null
     * @param string|null                                       $change      Where to change it by hand, e.g. the item's editor
     * @param list<array{label: string, q: string, runs: bool}> $options     What the words may mean instead, when they can mean
     *                                                                       more than one thing: each as the words that say it,
     *                                                                       and whether choosing it does it or shows its plan
     * @param string|null                                       $question    What the options answer, e.g. "Which one?"
     * @param string|null                                       $changeLabel The link to $change, when it isn't "Change something"
     */
    public function __construct(
        public string $action,
        public array $arguments,
        public array $parts,
        public array $steps,
        public ?string $command,
        public ?string $denied,
        public ?string $change,
        public array $options = [],
        public ?string $question = null,
        public ?string $changeLabel = null,
    ) {
    }
}
