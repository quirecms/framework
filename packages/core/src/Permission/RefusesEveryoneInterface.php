<?php

declare(strict_types=1);

namespace Quire\Permission;

/**
 * A rule that refuses some abilities to everyone, whoever they are and whatever the subject: e.g. "nobody
 * edits synced docs; the sync writes them". Implement it beside {@see AbilityRuleInterface} so that a
 * role confers what it really allows: an ability refused to everyone is no part of any role, and giving
 * the role doesn't take holding it.
 *
 * A rule that refuses only some users, or only some subjects, doesn't refuse everyone: say false for those.
 * Saying true for an ability that decide() can allow lets anyone who gives roles hand it out without
 * holding it. Derive decide() from refusesEveryone(), so the two can't disagree:
 *
 *     public function decide(string $ability, ?UserInterface $user, mixed $subject): ?bool
 *     {
 *         return $this->refusesEveryone($ability) ? false : null;
 *     }
 *
 * @api
 */
interface RefusesEveryoneInterface
{
    /**
     * True only when {@see AbilityRuleInterface::decide()} refuses the ability for every user and subject.
     */
    public function refusesEveryone(string $ability): bool;
}
