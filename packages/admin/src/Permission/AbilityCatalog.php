<?php

declare(strict_types=1);

namespace Quire\Admin\Permission;

use Quire\Content\Type\ContentTypeRegistry;
use Quire\Extension\InstalledExtensions;
use Quire\Permission\Permissions;
use Quire\Routing\AdminAccessListener;
use Quire\Translation\Labels;
use Quire\User\Role;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The abilities as people read them: those of content as a grid of types and actions, the others by the
 * extension that declares them and their group, each with its label. And what doesn't fit together in a
 * set of abilities, e.g. editing content without being able to open the admin.
 *
 * @internal
 *
 * @phpstan-type Entry array{name: string, label: string, description: ?string, strict: bool, admin: bool}
 * @phpstan-type Grid array{actions: array<string, string>, types: list<array{id: string, name: string, abilities: array<string, string>}>}
 * @phpstan-type Section array{owner: string, label: string, groups: array<string, array{label: string, abilities: list<Entry>}>}
 */
final readonly class AbilityCatalog
{
    /** The actions of content, in the grid's order, by ability suffix */
    public const array ACTIONS = ['view', 'view_drafts', 'create', 'edit_own', 'edit_any', 'publish', 'review', 'delete'];

    /** What people do with content, in the order a sentence says it, by the actions that let them */
    private const array VERBS = ['read' => ['view'], 'write' => ['create', 'edit_own'], 'edit_any' => ['edit_any'], 'review' => ['review'], 'publish' => ['publish'], 'delete' => ['delete']];

    /** Content actions that are done in the admin */
    private const array ADMIN_ACTIONS = ['create', 'edit_own', 'edit_any', 'publish', 'review', 'delete'];

    public function __construct(
        private Permissions $permissions,
        private ContentTypeRegistry $types,
        private InstalledExtensions $extensions,
        private TranslatorInterface $translator,
        private Labels $labels,
    ) {
    }

    /**
     * @return Grid
     */
    public function contentGrid(): array
    {
        $types = [];

        foreach ($this->types->all() as $type) {
            $abilities = [];

            foreach (self::ACTIONS as $action) {
                $name = \sprintf('content.%s.%s', $type->id, $action);

                if ($this->permissions->has($name)) {
                    $abilities[$action] = $name;
                }
            }

            $types[] = ['id' => $type->id, 'name' => $this->labels->type($type, plural: true), 'abilities' => $abilities];
        }

        return [
            'actions' => array_combine(self::ACTIONS, array_map(fn (string $action): string => $this->translator->trans('abilities.action.'.$action, [], 'quire-admin'), self::ACTIONS)),
            'types' => $types,
        ];
    }

    /**
     * What a role may do, in a sentence, e.g. "As Editor, they can write, review and publish posts, and
     * write pages. Also: Use the admin interface." Only what it may do beyond everyone.
     */
    public function sentence(string $role): string
    {
        $label = $this->labels->role($role);

        if (Role::ADMIN === $role) {
            return $this->withProtected($this->translator->trans('As {role}, they can do everything except use protected permissions.', ['role' => $label], 'quire-admin'));
        }

        [$phrases, $others] = $this->gives($role);
        $sentence = [] === $phrases
            ? $this->translator->trans('As {role}, they can see what everyone sees.', ['role' => $label], 'quire-admin')
            : $this->translator->trans('As {role}, they can {what}.', ['role' => $label, 'what' => $this->list($phrases)], 'quire-admin');

        return [] === $others ? $sentence : $sentence.' '.$this->also($others);
    }

    /**
     * What a role gives, in a line beside its name, e.g. "Can write, review and publish Posts.".
     */
    public function summary(string $role): string
    {
        if (Role::ADMIN === $role) {
            return $this->withProtected($this->translator->trans('Can do everything except use protected permissions.', [], 'quire-admin'));
        }

        [$phrases, $others] = $this->gives($role);

        if ([] === $phrases) {
            return [] === $others ? $this->translator->trans('Sees what everyone sees.', [], 'quire-admin') : implode('; ', $others).'.';
        }

        $can = $this->translator->trans('Can {what}.', ['what' => $this->list($phrases)], 'quire-admin');

        return [] === $others ? $can : $can.' '.$this->also($others);
    }

    /**
     * The admins' sentence, with the protected permissions they were given after all: whoever gives someone
     * the role gives those too.
     */
    private function withProtected(string $sentence): string
    {
        $given = $this->protectedOf(Role::ADMIN);

        return [] === $given ? $sentence : $sentence.' '.$this->also($given);
    }

    /**
     * The protected permissions a role gives, by their names.
     *
     * @return list<string>
     */
    public function protectedOf(string $role): array
    {
        return array_map($this->labels->abilityName(...), $this->permissions->strictAbilitiesOf($role));
    }

    /**
     * @param list<string> $others
     */
    private function also(array $others): string
    {
        return $this->translator->trans('Also: {abilities}.', ['abilities' => implode('; ', $others)], 'quire-admin');
    }

    /**
     * What a role gives beyond everyone: with content, in phrases, and its other abilities.
     *
     * @return array{list<string>, list<string>}
     */
    private function gives(string $role): array
    {
        $mine = fn (string $ability): bool => $this->permissions->allows([$role], $ability) && !$this->permissions->allows([Role::GUEST], $ability);
        $byVerbs = [];

        foreach ($this->types->all() as $type) {
            $verbs = array_keys(array_filter(self::VERBS, fn (array $actions): bool => array_any($actions, fn (string $action): bool => $this->permissions->has(\sprintf('content.%s.%s', $type->id, $action)) && $mine(\sprintf('content.%s.%s', $type->id, $action)))));

            if ([] !== $verbs) {
                $byVerbs[implode(',', $verbs)][] = $this->labels->type($type, plural: true);
            }
        }

        $phrases = [];

        foreach ($byVerbs as $verbs => $types) {
            $phrases[] = $this->translator->trans('{verbs} {types}', [
                'verbs' => $this->list(array_map(fn (string $verb): string => $this->translator->trans('role.verb.'.$verb, [], 'quire-admin'), explode(',', $verbs))),
                'types' => $this->list($types),
            ], 'quire-admin');
        }

        $others = [];

        foreach (array_keys($this->permissions->abilities()) as $name) {
            if (!$this->isContent($name) && $mine($name)) {
                $others[] = $this->labels->ability($name);
            }
        }

        return [$phrases, $others];
    }

    /**
     * The abilities that aren't content's, by the extension that declares them (core first), then group.
     *
     * @param list<string>|null $only Only these
     *
     * @return list<Section>
     */
    public function sections(?array $only = null): array
    {
        $sections = [];

        foreach ($this->permissions->abilities() as $name => $ability) {
            if ($this->isContent($name) || (null !== $only && !\in_array($name, $only, true))) {
                continue;
            }

            $owner = $ability['owner'];
            $group = $ability['group'] ?? '';
            $sections[$owner] ??= ['owner' => $owner, 'label' => $this->ownerLabel($owner), 'groups' => []];
            $sections[$owner]['groups'][$group] ??= ['label' => $this->groupLabel($group), 'abilities' => []];
            $sections[$owner]['groups'][$group]['abilities'][] = $this->entry($name);
        }

        uasort($sections, static fn (array $a, array $b): int => ['core' !== $a['owner'], $a['label']] <=> ['core' !== $b['owner'], $b['label']]);

        return array_values($sections);
    }

    /**
     * @return Entry
     */
    public function entry(string $name): array
    {
        $ability = $this->permissions->abilities()[$name];

        return [
            'name' => $name,
            'label' => $this->labels->abilityName($name),
            'description' => $this->description($name),
            'strict' => $ability['strict'],
            'admin' => 'admin' === $ability['group'],
        ];
    }

    /**
     * What the ability is, in full, when {@see Labels::abilityName()} says less; else null.
     */
    public function description(string $name): ?string
    {
        $label = $this->labels->ability($name);

        return $label === $this->labels->abilityName($name) ? null : $label;
    }

    public function label(string $name): string
    {
        return $this->labels->ability($name);
    }

    public function isContent(string $name): bool
    {
        return 'content' === ($this->permissions->abilities()[$name]['group'] ?? null) && str_starts_with($name, 'content.');
    }

    /**
     * What doesn't fit together in a role's abilities, in plain words: abilities that can only be used in
     * the admin, without being able to open it.
     *
     * @param list<string> $abilities
     *
     * @return list<string>
     */
    public function problems(string $role, array $abilities): array
    {
        if (Role::ADMIN === $role || Role::GUEST === $role || \in_array(AdminAccessListener::ABILITY, $abilities, true)) {
            return [];
        }

        $needAdmin = array_filter($abilities, fn (string $name): bool => ($this->permissions->abilities()[$name]['group'] ?? null) === 'admin'
            || ($this->isContent($name) && \in_array(substr($name, (int) strrpos($name, '.') + 1), self::ADMIN_ACTIONS, true)));

        if ([] === $needAdmin) {
            return [];
        }

        return [$this->translator->trans('Some of what they may do is done in the admin, but they can\'t open it: {abilities}. Add “{access}”, or remove those.', [
            'abilities' => implode('; ', array_map($this->label(...), \array_slice(array_values($needAdmin), 0, 3))).(\count($needAdmin) > 3 ? ' …' : ''),
            'access' => $this->label(AdminAccessListener::ABILITY),
        ], 'quire-admin')];
    }

    private function ownerLabel(string $owner): string
    {
        return 'core' === $owner ? 'Quire' : ($this->extensions->all()[$owner]->title ?? $owner);
    }

    private function groupLabel(string $group): string
    {
        if ('' === $group) {
            return '';
        }

        $key = 'abilities.group.'.$group;
        $label = $this->translator->trans($key, [], 'quire-admin');

        return $label !== $key ? $label : ucfirst(str_replace(['-', '_'], ' ', $group));
    }

    /**
     * @param list<string> $items
     */
    private function list(array $items): string
    {
        return (string) new \IntlListFormatter($this->translator->getLocale())->format($items);
    }
}
