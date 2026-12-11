<?php

declare(strict_types=1);

namespace Quire\Permission\Internal;

use Quire\Content\ManagedContent;
use Quire\Permission\AbilityRuleInterface;
use Quire\Permission\RefusesEveryoneInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Nobody creates, changes, publishes or deletes items of a managed type: their extension's code writes them
 * ({@see ManagedContent}). Refusing the abilities is what hides the admin's buttons for them; the writer
 * refuses the writes as well.
 *
 * @internal
 */
final readonly class ManagedContentRule implements AbilityRuleInterface, RefusesEveryoneInterface
{
    private const array WRITES = ['create', 'edit_own', 'edit_any', 'publish', 'review', 'delete'];

    public function __construct(
        private ManagedContent $managed,
    ) {
    }

    public function decide(string $ability, ?UserInterface $user, mixed $subject): ?bool
    {
        return $this->refusesEveryone($ability) ? false : null;
    }

    public function refusesEveryone(string $ability): bool
    {
        return 1 === preg_match('/^content\.([a-z][a-z0-9_]*)\.([a-z_]+)$/D', $ability, $parts)
            && \in_array($parts[2], self::WRITES, true)
            && $this->managed->isManaged($parts[1]);
    }
}
