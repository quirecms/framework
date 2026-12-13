<?php

declare(strict_types=1);

namespace Quire\Settings;

use Quire\Permission\Delegation;
use Quire\Permission\Permissions;
use Quire\Permission\StrictGrants;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Whether a person may change a setting: managing settings isn't a way around the rest of the
 * admin. A setting another part of it owns takes that part's ability too (the active theme takes
 * "quire.themes.manage"), and the permission settings change only what the person could change on the
 * Roles page: abilities they hold themselves.
 *
 * Every path that writes settings for a person asks it: the import, the settings form and its "back to
 * the default", "setting.set" and its undo. The command line doesn't: it runs the site.
 *
 * @api
 */
final readonly class SettingAccess
{
    /** @internal */
    public const string STRICT = 'Protected permissions (%s) aren\'t given or taken away here. On the command line, "bin/console quire:permissions:give" does it for one person, and "grant" and "revoke" for a role.';

    /** @internal */
    public const string UNDECLARED_ROLE = 'The role "%s" also gives "%s", which nothing enabled declares, so it isn\'t given, taken away, copied or deleted here. Enable the extension it belongs to first.';

    public function __construct(
        private SettingsSchema $schema,
        private Settings $settings,
        private Permissions $permissions,
        private Delegation $delegation,
    ) {
    }

    /**
     * Why the person may not set the setting to the value, or null when they may.
     */
    public function refusal(UserInterface $actor, string $key, mixed $value): ?string
    {
        if (StrictGrants::CONTACT === $key) {
            return \sprintf('Whom to tell about protected permissions is set on the command line only: "bin/console quire:settings:set %s".', StrictGrants::CONTACT);
        }

        $ability = $this->schema->has($key) ? $this->schema->get($key)->ability : null;

        if (null !== $ability && [] !== $this->delegation->missing($actor, [$ability])) {
            return \sprintf('Changing it takes the right %s, which you don\'t have.', $this->delegation->labels([$ability]));
        }

        $undeclared = Permissions::SETTING === $key ? $this->changedUndeclared($value) : [];

        if ([] !== $undeclared) {
            return \sprintf('It gives or takes away "%s", which nothing enabled declares. Enable the extension it belongs to first.', implode('", "', $undeclared));
        }

        foreach (Permissions::ROLES_SETTING === $key ? $this->changedRoles($value) : [] as $role) {
            $undeclared = $this->permissions->undeclaredAbilitiesOf($role);

            if ([] !== $undeclared) {
                return \sprintf(self::UNDECLARED_ROLE, $role, implode('", "', $undeclared));
            }
        }

        $touched = match ($key) {
            Permissions::SETTING => $this->changedAbilities($value),
            Permissions::ROLES_SETTING => $this->abilitiesOfChangedRoles($value),
            default => [],
        };
        $missing = [] === $touched ? [] : $this->delegation->missing($actor, $touched);

        if ([] !== $missing) {
            return \sprintf('It gives or takes away %s, which you don\'t have yourself.', $this->delegation->labels($missing));
        }

        $strict = array_values(array_filter($touched, $this->permissions->isStrict(...)));

        return [] === $strict ? null : \sprintf(self::STRICT, $this->delegation->labels($strict));
    }

    /**
     * The refusals of several changes, by key: none when they may make them all.
     *
     * @param array<string, mixed> $values
     *
     * @return array<string, string>
     */
    public function refusals(UserInterface $actor, array $values): array
    {
        $refusals = [];

        foreach ($values as $key => $value) {
            $refusal = $this->refusal($actor, $key, $value);

            if (null !== $refusal) {
                $refusals[$key] = $refusal;
            }
        }

        return $refusals;
    }

    /**
     * The abilities nothing enabled declares that the value changes, against the current one: nobody can
     * say whether the person holds them.
     *
     * @return list<string>
     */
    private function changedUndeclared(mixed $value): array
    {
        $now = $this->permissions->undeclaredFrom($this->settings->get(Permissions::SETTING));
        $then = $this->permissions->undeclaredFrom($value);

        return array_values(array_filter(array_keys($now + $then), static fn (string $ability): bool => ($now[$ability] ?? null) !== ($then[$ability] ?? null)));
    }

    /**
     * The abilities whose roles the value changes, against the current one.
     *
     * @return list<string>
     */
    private function changedAbilities(mixed $value): array
    {
        $now = $this->permissions->grantsFrom($this->settings->get(Permissions::SETTING));
        $then = $this->permissions->grantsFrom($value);
        $changed = [];

        foreach ($then as $ability => $roles) {
            $before = $now[$ability] ?? [];
            sort($before);
            sort($roles);

            if ($before !== $roles) {
                $changed[] = $ability;
            }
        }

        return $changed;
    }

    /**
     * The abilities of the site's roles the value takes away, whose holders lose them, and of those it
     * adds: a role removed here earlier kept its grants, so it comes back with them.
     *
     * @return list<string>
     */
    private function abilitiesOfChangedRoles(mixed $value): array
    {
        $changed = $this->changedRoles($value);

        return array_values(array_filter(array_keys($this->permissions->abilities()), fn (string $ability): bool => [] !== $changed && $this->permissions->allows($changed, $ability)));
    }

    /**
     * @return list<string>
     */
    private function changedRoles(mixed $value): array
    {
        $now = array_keys($this->permissions->siteRoles());
        $then = \is_array($value) ? array_map(\strval(...), array_keys($value)) : [];

        return [...array_values(array_diff($now, $then)), ...array_values(array_diff($then, $now))];
    }
}
