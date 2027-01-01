<?php

declare(strict_types=1);

namespace Quire\Permission\Internal;

use Quire\Permission\Exception\InvalidRoleException;
use Quire\Permission\Permissions;
use Quire\Permission\SiteRoles;
use Quire\Translation\Labels;
use Quire\User\User;
use Quire\User\UserRepository;
use Quire\User\UserWriter;

/**
 * Gives one person a protected permission. Abilities belong to roles, so each such ability has a site role
 * that gives only it, made when the first person gets it and deleted when the last one loses it: what the
 * roles' page shows is all there is.
 *
 * It asks nothing: {@see \Quire\Permission\StrictGrants} does, for people; the command line may.
 *
 * @internal
 */
final readonly class PersonalRoles
{
    private const int NAME_MAX_LENGTH = 32;

    private const int LABEL_MAX_LENGTH = 50;

    public function __construct(
        private Permissions $permissions,
        private SiteRoles $roles,
        private UserWriter $writer,
        private UserRepository $users,
        private Labels $labels,
        private AccessLock $lock,
    ) {
    }

    /**
     * The name of the ability's role, whether or not it exists.
     */
    public function nameFor(string $ability): string
    {
        return self::name($ability);
    }

    /**
     * The protected permission the role is there to give to single people, or null when it's a role like any
     * other: also one whose permission belongs to a disabled extension.
     */
    public static function abilityOf(string $role, Permissions $permissions): ?string
    {
        return array_find(array_keys($permissions->abilities()), static fn (string $ability): bool => $permissions->isStrict($ability) && self::name($ability) === $role && self::isOnlyFor($ability, $permissions));
    }

    private static function name(string $ability): string
    {
        $name = trim((string) preg_replace(['/[^a-z0-9_]+/', '/_{2,}/'], ['-', '_'], strtolower($ability)), '-_');

        return \strlen($name) <= self::NAME_MAX_LENGTH ? $name : rtrim(substr($name, 0, self::NAME_MAX_LENGTH - 9), '-_').'-'.hash('xxh32', $ability);
    }

    /**
     * Whether the role with that name gives exactly the ability: the site may have changed it since.
     */
    public function givesOnly(string $ability): bool
    {
        return self::isOnlyFor($ability, $this->permissions);
    }

    private static function isOnlyFor(string $ability, Permissions $permissions): bool
    {
        $name = self::name($ability);
        // Grants of a disabled extension's abilities count: they hold once it's enabled
        $granted = array_keys(array_filter($permissions->changes()['grant'], static fn (array $roles): bool => \in_array($name, $roles, true)));

        return isset($permissions->siteRoles()[$name]) && [$ability] === $granted;
    }

    /**
     * Whether the user has the ability's role. The name alone isn't enough: a role removed earlier may have
     * left it with them.
     */
    public function has(User $user, string $ability): bool
    {
        $name = $this->nameFor($ability);

        return $user->hasRole($name) && $this->permissions->hasRole($name);
    }

    /**
     * @return string The role
     *
     * @throws InvalidRoleException when the ability's role gives something else by now
     */
    public function give(User $user, string $ability): string
    {
        $name = $this->nameFor($ability);
        $this->lock->during(function () use ($user, $ability, $name): void {
            if (!$this->permissions->hasRole($name)) {
                $this->roles->create($name, mb_strimwidth($this->labels->abilityName($ability), 0, self::LABEL_MAX_LENGTH, '…'));
                $this->permissions->grant($name, [$ability]);
            }

            $this->assertGivesOnly($ability);
            $this->writer->changeRoles($user->id, [$name], []);
        });

        return $name;
    }

    /**
     * @return string The role
     *
     * @throws InvalidRoleException when the ability's role gives something else by now
     */
    public function takeBack(User $user, string $ability): string
    {
        $name = $this->nameFor($ability);
        $this->lock->during(function () use ($user, $ability, $name): void {
            $this->assertGivesOnly($ability);
            $this->writer->changeRoles($user->id, [], [$name]);

            if (0 === $this->users->count($name)) {
                $this->roles->delete($name);
            }
        });

        return $name;
    }

    private function assertGivesOnly(string $ability): void
    {
        if (!$this->givesOnly($ability)) {
            throw new InvalidRoleException(\sprintf('The role "%s" is kept for people who get only “%s”, and gives something else on this site. Use another role instead.', $this->nameFor($ability), $this->labels->ability($ability)));
        }
    }
}
