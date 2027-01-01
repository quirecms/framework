<?php

declare(strict_types=1);

namespace Quire\Admin\Permission;

use Quire\Extend\ExtenderContext;
use Quire\Extension\InstalledExtensions;
use Quire\Permission\AccessCause;
use Quire\Permission\AccessCauseKind;
use Quire\Permission\AccessExplanation;
use Quire\Permission\Permissions;
use Quire\Translation\Labels;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Why someone may or may not do something, in the page's language, with the names of roles and
 * extensions: what {@see AccessExplanation::$causes} says as facts.
 *
 * @internal
 */
final readonly class AccessReasons
{
    public function __construct(
        private Permissions $permissions,
        private InstalledExtensions $installed,
        private Labels $labels,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return list<array{text: string, rule: ?string}> The rule's class is for "Developer details"
     */
    public function of(AccessExplanation $explanation, string $ability): array
    {
        // Of core's permissions, only those for content are about an item: changing the site's settings isn't.
        // An extension's may be about one of its own.
        $perItem = str_starts_with($ability, 'content.') || ExtenderContext::CORE !== ($this->permissions->abilities()[$ability]['owner'] ?? null);
        $causes = array_filter($explanation->causes, static fn (AccessCause $cause): bool => $perItem || AccessCauseKind::PerItem !== $cause->kind);

        return array_map(fn (AccessCause $cause): array => ['text' => $this->text($cause), 'rule' => $cause->rule], array_values($causes));
    }

    private function text(AccessCause $cause): string
    {
        // A role of the host application that isn't one here has no name to show, and gives nothing
        $roles = array_map($this->labels->role(...), array_values(array_filter($cause->roles, $this->permissions->hasRole(...))));
        $named = ['role' => $roles[0] ?? '', 'roles' => implode(', ', $roles), 'count' => \count($roles)];

        return match ($cause->kind) {
            AccessCauseKind::UnknownAbility => $this->say('This permission doesn’t exist on this site.'),
            AccessCauseKind::Suspended => $this->say('They’re suspended, so they can’t sign in. Like any visitor, they can still do what everyone may.'),
            AccessCauseKind::Admin => $this->say('As {role}, they can do everything except use protected permissions.', $named),
            AccessCauseKind::Role => $this->say('Their role {role} gives it.', $named),
            AccessCauseKind::RoleAdded => $this->say('Their role {role} gives it. It was added to that role on this site.', $named),
            AccessCauseKind::Personal => $this->say('It was given to them personally.'),
            AccessCauseKind::Everyone => $this->say('Everyone has it, also without signing in.'),
            AccessCauseKind::EveryoneAdded => $this->say('Everyone has it, also without signing in. This was added on this site.'),
            AccessCauseKind::RuleGrants => $this->rule($cause, true),
            AccessCauseKind::RuleRefuses => $this->rule($cause, false),
            AccessCauseKind::NoneOfTheirRoles => [] === $roles
                ? $this->say('They have no roles, and it isn’t something everyone may do.')
                : $this->say('{count, plural, one {Their role {role} doesn’t give it.} other {None of their roles ({roles}) gives it.}}', $named),
            AccessCauseKind::NoRoles => $this->say('They have no roles, and it isn’t something everyone may do.'),
            AccessCauseKind::Protected => $this->say('It\'s a protected permission: even admins need it given to them.'),
            AccessCauseKind::TakenFromRoles => [] === $roles
                ? $this->say('They have no roles, and it isn’t something everyone may do.')
                : $this->say('{count, plural, one {Their role {role} no longer gives it: it was taken away on this site.} other {Their roles {roles} no longer give it: it was taken away on this site.}}', $named),
            AccessCauseKind::TakenFromEveryone => $this->say('It was taken away from everyone on this site.'),
            AccessCauseKind::OwnOnly => $this->say('Only for items they wrote.'),
            // @phpstan-ignore match.alwaysTrue (a later core may know kinds that this version of the admin doesn't)
            AccessCauseKind::PerItem => $this->say('For a particular item, an extension may decide differently.'),
            default => $this->say('Something else on this site decides this.'),
        };
    }

    private function rule(AccessCause $cause, bool $grants): string
    {
        // The only rule of core's that refuses is for items an extension keeps up to date
        if (ExtenderContext::CORE === $cause->owner) {
            return $this->say($grants ? 'Something else on this site decides this.' : 'Nobody can do this by hand: an extension keeps these items up to date.');
        }

        $name = ($this->installed->extensionsAndThemes()[$cause->owner ?? ''] ?? null)?->title;

        return match (true) {
            null === $name => $this->say($grants ? 'A rule of this site gives it to them.' : 'A rule of this site doesn’t allow it, whatever their roles say.'),
            $this->installed->hasTheme($cause->owner ?? '') => $this->say($grants ? 'The theme {name} gives it to them.' : 'The theme {name} doesn’t allow it, whatever their roles say.', ['name' => $name]),
            $grants => $this->say('The extension {name} gives it to them.', ['name' => $name]),
            default => $this->say('The extension {name} doesn’t allow it, whatever their roles say.', ['name' => $name]),
        };
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function say(string $text, array $parameters = []): string
    {
        return $this->translator->trans($text, $parameters, 'quire-admin');
    }
}
