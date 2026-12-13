<?php

declare(strict_types=1);

namespace Quire\Admin\Permission;

use Quire\Permission\StrictGrants;
use Quire\Translation\Labels;
use Quire\User\CurrentUser;
use Quire\User\User;
use Quire\User\UserRepository;

/**
 * What the admin's pages say about a protected permission: why it's protected, who has it, who can give
 * it, and what's missing before anyone can.
 *
 * @phpstan-type Facts array{name: string, label: string, why: ?string, people: list<array{id: string, name: string, self: bool, active: bool}>, roles: list<array{name: string, label: string, users: int}>, givers: list<string>, may_give: bool, unavailable: ?string, contact: ?string, reach: int, mapped: bool}
 *
 * @internal
 */
final readonly class ProtectedPermissions
{
    public function __construct(
        private StrictGrants $grants,
        private Labels $labels,
        private UserRepository $users,
        private CurrentUser $current,
    ) {
    }

    /**
     * @return Facts
     */
    public function facts(string $ability): array
    {
        $self = $this->current->get()?->id;
        $holders = $this->grants->holders($ability);
        $mayGive = $this->grants->mayGive($ability);
        $reach = $this->grants->reach($ability);

        return [
            'name' => $ability,
            'label' => $this->labels->ability($ability),
            'why' => $this->labels->abilityWhy($ability),
            'people' => array_map(static fn (User $user): array => ['id' => $user->id, 'name' => $user->displayName, 'self' => $user->id === $self, 'active' => $user->isActive()], $holders['people']),
            'roles' => array_map(fn (string $role): array => ['name' => $role, 'label' => $this->labels->role($role), 'users' => $this->users->countActive([$role])], $holders['roles']),
            // The others: whoever reads it knows that they can themselves
            'givers' => array_values(array_map(static fn (User $user): string => $user->displayName, array_filter($this->grants->givers(), static fn (User $user): bool => $user->id !== $self))),
            'may_give' => $mayGive,
            'unavailable' => $mayGive ? $this->grants->unavailable() : null,
            'contact' => $mayGive ? $this->grants->contact() : null,
            'reach' => $reach['people'],
            'mapped' => $reach['mapped'],
        ];
    }

    /**
     * The roles it can be given to, with how many active people have each.
     *
     * @return array<string, array{label: string, users: int}>
     */
    public function rolesFor(string $ability): array
    {
        $roles = [];

        foreach ($this->grants->rolesFor($ability) as $role) {
            $roles[$role] = ['label' => $this->labels->role($role), 'users' => $this->users->countActive([$role])];
        }

        return $roles;
    }
}
