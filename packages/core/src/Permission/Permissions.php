<?php

declare(strict_types=1);

namespace Quire\Permission;

use Quire\Extend\Permissions as PermissionsExtender;
use Quire\Permission\Internal\AccessLock;
use Quire\Settings\Event\SettingChanged;
use Quire\Settings\Settings;
use Quire\User\Role;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The roles, the abilities, and which roles have which ability.
 *
 * Each ability has default roles, declared with it. What admins change is kept as grants and revocations
 * on top of the defaults (the setting "quire.permissions.grants"), so an extension enabled later brings its
 * defaults while every change admins made stays. Check abilities with Symfony's is_granted(), which also
 * applies the rules of extensions; this tells what roles alone allow.
 *
 * @phpstan-type Ability array{label: string, group: ?string, roles: list<string>, strict: bool, owner: string, type?: string, text?: string, why?: ?string, short?: ?string}
 *
 * @api
 */
#[AsEventListener(event: SettingChanged::class, method: 'reset')]
final class Permissions implements ResetInterface
{
    public const string SETTING = 'quire.permissions.grants';

    /** Roles the site added at runtime, name => label (see {@see SiteRoles}) */
    public const string ROLES_SETTING = 'quire.permissions.roles';

    /** @var array<string, list<string>>|null Ability => roles, for this request */
    private ?array $grants = null;

    /**
     * @param array{roles: array<string, array{label: string, owner: string}>, abilities: array<string, Ability>, rules: list<array{class: string, owner: string}>} $config
     */
    public function __construct(
        private readonly Settings $settings,
        #[Autowire(param: PermissionsExtender::PARAMETER)]
        private readonly array $config,
        private readonly AccessLock $lock,
    ) {
    }

    /**
     * @return array<string, string> Name => label, "guest" first, then declared roles, then the site's own
     */
    public function roles(): array
    {
        return [Role::GUEST => 'Everyone', ...array_map(static fn (array $role): string => $role['label'], $this->config['roles']), ...$this->siteRoles()];
    }

    /**
     * Roles the site added at runtime, as opposed to those core and extensions declare.
     *
     * @return array<string, string> Name => label
     */
    public function siteRoles(): array
    {
        $value = $this->settings->get(self::ROLES_SETTING);
        $roles = [];

        foreach (\is_array($value) ? $value : [] as $name => $label) {
            if (\is_string($name) && \is_string($label) && !isset($this->config['roles'][$name]) && Role::GUEST !== $name) {
                $roles[$name] = $label;
            }
        }

        return $roles;
    }

    /**
     * The extension that declared the role, "core" for core's and Everyone, null for the site's own.
     */
    public function roleOwner(string $role): ?string
    {
        return Role::GUEST === $role ? 'core' : $this->config['roles'][$role]['owner'] ?? null;
    }

    public function hasRole(string $role): bool
    {
        return isset($this->roles()[$role]);
    }

    /**
     * @return array<string, Ability> By name
     */
    public function abilities(): array
    {
        return $this->config['abilities'];
    }

    public function has(string $ability): bool
    {
        return isset($this->config['abilities'][$ability]);
    }

    /**
     * Whether the ability is protected: no role has it until it's given, admins included.
     */
    public function isStrict(string $ability): bool
    {
        return $this->config['abilities'][$ability]['strict'] ?? false;
    }

    /**
     * The protected abilities the role has.
     *
     * @return list<string>
     */
    public function strictAbilitiesOf(string $role): array
    {
        return array_values(array_filter($this->abilitiesOf($role), $this->isStrict(...)));
    }

    /**
     * The abilities given to the role that nothing enabled declares, e.g. those of a disabled extension: it
     * has them once that's enabled, and until then nobody can say whether they're protected.
     *
     * @return list<string>
     */
    public function undeclaredAbilitiesOf(string $role): array
    {
        $undeclared = $this->undeclaredFrom($this->settings->get(self::SETTING));

        return array_keys(array_filter($undeclared, static fn (array $roles): bool => \in_array($role, $roles['grant'], true) && !\in_array($role, $roles['revoke'], true)));
    }

    /**
     * The roles that have the ability now, defaults and changes included.
     *
     * @return list<string>
     */
    public function rolesWith(string $ability): array
    {
        return $this->grants()[$ability] ?? [];
    }

    /**
     * Whether any of the roles has the ability. Admins have every ability that isn't strict.
     *
     * @param list<string> $roles
     */
    public function allows(array $roles, string $ability): bool
    {
        if (!$this->has($ability)) {
            return false;
        }

        if (\in_array(Role::ADMIN, $roles, true) && !$this->config['abilities'][$ability]['strict']) {
            return true;
        }

        return [] !== array_intersect($roles, $this->rolesWith($ability));
    }

    /**
     * The roles that have the ability by default, as declared.
     *
     * @return list<string>
     */
    public function defaultRolesWith(string $ability): array
    {
        return $this->config['abilities'][$ability]['roles'] ?? [];
    }

    /**
     * The abilities the role has through its grants, defaults and changes included; not those admins
     * have because they have every ability that isn't strict.
     *
     * @return list<string>
     */
    public function abilitiesOf(string $role): array
    {
        return array_keys(array_filter($this->grants(), static fn (array $roles): bool => \in_array($role, $roles, true)));
    }

    /**
     * @param list<string> $abilities
     */
    public function grant(string $role, array $abilities): void
    {
        $this->lock->during(fn () => $this->store($this->change($this->changes(), $role, $abilities, 'grant', 'revoke')));
    }

    /**
     * @param list<string> $abilities
     */
    public function revoke(string $role, array $abilities): void
    {
        $this->lock->during(fn () => $this->store($this->change($this->changes(), $role, $abilities, 'revoke', 'grant')));
    }

    /**
     * Grants and revokes at once, and leaves the role's other abilities as they are: unlike
     * {@see self::setAbilities()}, a list made from what was read earlier undoes nothing changed since.
     *
     * @param list<string> $grant
     * @param list<string> $revoke
     */
    public function changeAbilities(string $role, array $grant, array $revoke): void
    {
        $this->lock->during(fn () => $this->store($this->change($this->change($this->changes(), $role, $grant, 'grant', 'revoke'), $role, $revoke, 'revoke', 'grant')));
    }

    /**
     * Gives the role exactly these abilities, at once: the others it had are revoked.
     *
     * @param list<string> $abilities
     */
    public function setAbilities(string $role, array $abilities): void
    {
        $this->lock->during(function () use ($role, $abilities): void {
            $changes = $this->change($this->changes(), $role, $abilities, 'grant', 'revoke');
            $this->store($this->change($changes, $role, array_values(array_diff($this->abilitiesOf($role), $abilities)), 'revoke', 'grant'));
        });
    }

    /**
     * Forgets the role's grants and revocations, e.g. when the role is deleted.
     *
     * @internal
     */
    public function forgetRole(string $role): void
    {
        $this->lock->during(function () use ($role): void {
            $changes = $this->changes();

            foreach (['grant', 'revoke'] as $kind) {
                foreach ($changes[$kind] as $ability => $roles) {
                    $changes[$kind][$ability] = array_values(array_diff($roles, [$role]));
                }
            }

            $this->store($changes);
        });
    }

    /**
     * Back to the declared defaults, for the given abilities or all.
     *
     * @param list<string>|null $abilities
     */
    public function restoreDefaults(?array $abilities = null): void
    {
        $this->lock->during(function () use ($abilities): void {
            if (null === $abilities) {
                $this->settings->restoreDefault(self::SETTING);

                return;
            }

            $changes = $this->changes();

            foreach ($abilities as $ability) {
                unset($changes['grant'][$ability], $changes['revoke'][$ability]);
            }

            $this->store($changes);
        });
    }

    /**
     * What admins changed, relative to the defaults.
     *
     * @return array{grant: array<string, list<string>>, revoke: array<string, list<string>>}
     */
    public function changes(): array
    {
        return $this->changesFrom($this->settings->get(self::SETTING));
    }

    /**
     * The roles of each ability, had the setting {@see self::SETTING} this value; e.g. to compare two
     * values of it.
     *
     * @return array<string, list<string>> Ability => roles
     *
     * @internal
     */
    public function grantsFrom(mixed $value): array
    {
        $changes = $this->changesFrom($value);
        $grants = [];

        foreach ($this->config['abilities'] as $name => $ability) {
            $roles = array_diff([...$ability['roles'], ...$changes['grant'][$name] ?? []], $changes['revoke'][$name] ?? []);
            $grants[$name] = array_values(array_unique($roles));
        }

        return $grants;
    }

    /**
     * The abilities a value of the setting {@see self::SETTING} changes that nothing enabled declares, e.g.
     * those of a disabled extension: they hold once it's enabled.
     *
     * @return array<string, array{grant: list<string>, revoke: list<string>}> Ability => roles
     *
     * @internal
     */
    public function undeclaredFrom(mixed $value): array
    {
        $undeclared = [];

        foreach ($this->changesFrom($value) as $kind => $changes) {
            foreach ($changes as $ability => $roles) {
                if (!$this->has($ability) && [] !== $roles) {
                    sort($roles);
                    $undeclared[$ability] ??= ['grant' => [], 'revoke' => []];
                    $undeclared[$ability][$kind] = $roles;
                }
            }
        }

        return $undeclared;
    }

    /**
     * @return array{grant: array<string, list<string>>, revoke: array<string, list<string>>}
     */
    private function changesFrom(mixed $value): array
    {
        $changes = ['grant' => [], 'revoke' => []];

        foreach (['grant', 'revoke'] as $kind) {
            foreach (\is_array($value) && \is_array($value[$kind] ?? null) ? $value[$kind] : [] as $ability => $roles) {
                if (\is_string($ability) && \is_array($roles)) {
                    $changes[$kind][$ability] = array_values(array_filter($roles, \is_string(...)));
                }
            }
        }

        return $changes;
    }

    /**
     * @return array<string, list<string>> Ability => roles
     */
    private function grants(): array
    {
        if (null !== $this->grants) {
            return $this->grants;
        }

        return $this->grants = $this->grantsFrom($this->settings->get(self::SETTING));
    }

    /**
     * @param array{grant: array<string, list<string>>, revoke: array<string, list<string>>} $changes
     * @param list<string>                                                                   $abilities
     * @param 'grant'|'revoke'                                                               $kind
     * @param 'grant'|'revoke'                                                               $opposite
     *
     * @return array{grant: array<string, list<string>>, revoke: array<string, list<string>>}
     */
    private function change(array $changes, string $role, array $abilities, string $kind, string $opposite): array
    {
        if (!$this->hasRole($role)) {
            throw new \InvalidArgumentException(\sprintf('Unknown role "%s". Roles: %s.', $role, implode(', ', array_keys($this->roles()))));
        }

        foreach ($abilities as $ability) {
            if (!$this->has($ability)) {
                throw new \InvalidArgumentException(\sprintf('Unknown ability "%s". See "bin/console quire:permissions:list".', $ability));
            }

            $changes[$opposite][$ability] = array_values(array_diff($changes[$opposite][$ability] ?? [], [$role]));
            $isDefault = \in_array($role, $this->config['abilities'][$ability]['roles'], true);

            // Only differences from the defaults are kept.
            if (('grant' === $kind) !== $isDefault) {
                $changes[$kind][$ability] = array_values(array_unique([...$changes[$kind][$ability] ?? [], $role]));
            }
        }

        return $changes;
    }

    /**
     * @param array{grant: array<string, list<string>>, revoke: array<string, list<string>>} $changes
     */
    private function store(array $changes): void
    {
        foreach (['grant', 'revoke'] as $kind) {
            $changes[$kind] = array_filter($changes[$kind], static fn (array $roles): bool => [] !== $roles);
            ksort($changes[$kind]);
        }

        $this->settings->set(self::SETTING, $changes);
        $this->grants = null;
    }

    /**
     * Forgets what was computed for this request, e.g. after a setting changed.
     */
    public function reset(): void
    {
        $this->grants = null;
    }
}
