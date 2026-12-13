<?php

declare(strict_types=1);

namespace Quire\Permission;

use Psr\Container\ContainerInterface;
use Quire\Extend\Permissions as PermissionsExtender;
use Quire\Translation\Labels;
use Quire\User\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Whether someone may give out, or act on, abilities: nobody hands out what they don't hold, and nobody
 * manages a user who holds something they don't. "Holds" is what {@see Access} says: their roles,
 * the site's grants and extensions' rules, as is_granted() decides it.
 *
 * Every path that gives out power asks it: granting abilities to a role, giving users roles, changing a
 * user's account, writing the permission settings. The command line doesn't: whoever runs bin/console
 * runs the site.
 *
 * Holding a strict ability isn't enough to give it, nor a role that has one ({@see self::strictRoles()}):
 * those go through {@see StrictGrants}, or the command line.
 *
 * A role confers what it really allows: an ability that a rule refuses to everyone
 * ({@see RefusesEveryoneInterface}), e.g. writing a managed type's items, is no part of it, so giving the
 * role doesn't take holding that ability.
 *
 *     $delegation->missing($actor, ['quire.extensions.manage']);   // what of these they lack
 *     $delegation->rolesBeyond($actor, ['admin']);                 // roles they may not give
 *     $delegation->beyond($actor, $kim);                           // what Kim holds and they don't
 *     $delegation->giversOf('quire.settings.manage');              // roles whose holders can give it
 *
 * @api
 */
final readonly class Delegation
{
    /** Giving users roles */
    private const string GIVE = 'quire.users.manage';

    /**
     * @param array{rules: list<array{class: string, owner: string}>} $config
     * @param ContainerInterface                                      $rules  The rule services, by class, set by the permissions pass
     */
    public function __construct(
        private Permissions $permissions,
        private Access $access,
        private Labels $labels,
        private TranslatorInterface $translator,
        #[Autowire(param: PermissionsExtender::PARAMETER)]
        private array $config,
        private ContainerInterface $rules,
    ) {
    }

    /**
     * The abilities of the list the actor doesn't hold.
     *
     * @param iterable<string> $abilities
     *
     * @return list<string>
     */
    public function missing(UserInterface $actor, iterable $abilities): array
    {
        $access = $this->access->for($actor);
        $missing = [];

        foreach ($abilities as $ability) {
            if (!\in_array($ability, $missing, true) && !$access->allows($ability)) {
                $missing[] = $ability;
            }
        }

        return $missing;
    }

    /**
     * The roles of the list that give an ability the actor doesn't hold, with those abilities.
     *
     * @param iterable<string> $roles
     *
     * @return array<string, list<string>> Role => abilities the actor lacks
     */
    public function rolesBeyond(UserInterface $actor, iterable $roles): array
    {
        $beyond = [];

        foreach ($roles as $role) {
            $missing = $this->missing($actor, $this->abilitiesOf([$role]));

            if ([] !== $missing) {
                $beyond[$role] = $missing;
            }
        }

        return $beyond;
    }

    /**
     * The abilities the target holds and the actor doesn't: the actor may manage the target only when
     * there are none.
     *
     * @return list<string>
     */
    public function beyond(UserInterface $actor, User $target): array
    {
        $theirs = $this->access->for($target);

        return $this->missing($actor, array_filter(array_keys($this->permissions->abilities()), $theirs->allows(...)));
    }

    /**
     * The roles whose holders can give an ability: those that may manage users and hold it themselves, and
     * for a strict ability, those that may give out such abilities.
     *
     * @return list<string> Role names
     */
    public function giversOf(string $ability): array
    {
        if ($this->permissions->isStrict($ability)) {
            return $this->permissions->rolesWith(StrictGrants::ABILITY);
        }

        if (!$this->permissions->has($ability)) {
            return [];
        }

        $givers = [];

        foreach (array_keys($this->permissions->roles()) as $role) {
            $abilities = $this->abilitiesOf([$role]);

            if (\in_array(self::GIVE, $abilities, true) && \in_array($ability, $abilities, true)) {
                $givers[] = $role;
            }
        }

        return $givers;
    }

    /**
     * The roles of the list that have strict abilities, with those: nobody gives or takes them, or makes
     * another role from them, like any role. Abilities that nothing enabled declares count, since they may
     * be strict ({@see Permissions::undeclaredAbilitiesOf()}).
     *
     * @param iterable<string> $roles
     *
     * @return array<string, list<string>> Role => its strict and undeclared abilities
     */
    public function strictRoles(iterable $roles): array
    {
        $strict = [];

        foreach ($roles as $role) {
            $strict[$role] = [...$this->permissions->strictAbilitiesOf($role), ...$this->permissions->undeclaredAbilitiesOf($role)];
        }

        return array_filter($strict, static fn (array $abilities): bool => [] !== $abilities);
    }

    /**
     * A sentence that says why, naming the first few abilities: for refusals.
     *
     * @param list<string> $abilities
     */
    public function labels(array $abilities): string
    {
        $labels = implode(', ', array_map(fn (string $ability): string => $this->translator->trans('“{name}”', ['name' => $this->labels->ability($ability)], 'quire'), \array_slice($abilities, 0, 3)));

        return \count($abilities) > 3 ? $this->translator->trans('{abilities} and {count} more', ['abilities' => $labels, 'count' => \count($abilities) - 3], 'quire') : $labels;
    }

    /**
     * @param list<string> $roles
     *
     * @return list<string>
     */
    private function abilitiesOf(array $roles): array
    {
        return array_values(array_filter(array_keys($this->permissions->abilities()), fn (string $ability): bool => $this->permissions->allows($roles, $ability) && !$this->refusedToEveryone($ability)));
    }

    private function refusedToEveryone(string $ability): bool
    {
        foreach ($this->config['rules'] as $rule) {
            $service = $this->rules->get($rule['class']);

            if ($service instanceof RefusesEveryoneInterface && $service->refusesEveryone($ability)) {
                return true;
            }
        }

        return false;
    }
}
