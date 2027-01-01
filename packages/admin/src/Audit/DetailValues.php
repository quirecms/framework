<?php

declare(strict_types=1);

namespace Quire\Admin\Audit;

use Quire\Admin\Content\ContentLists;
use Quire\Admin\Site\SettingsForm;
use Quire\Audit\AuditEntry;
use Quire\Content\Check\ContentChecker;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Type\ContentTypeDefinition;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Extension\InstalledExtensions;
use Quire\Permission\Permissions;
use Quire\Permission\StrictGrants;
use Quire\Settings\SettingsSchema;
use Quire\Settings\SettingType;
use Quire\Translation\Labels;
use Quire\Translation\Locales;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What an audit entry's details say, in words: a permission, role, field, status or setting's value by its
 * name in the page's language. The log keeps IDs, so the name is looked up when it's shown. What can't be
 * said in words is null, never the ID: a page shows that only with "Developer details".
 *
 * @internal
 */
final readonly class DetailValues
{
    /** What core's actions start with. Extensions name their details as they like, so only core's are looked up. */
    private const array CORE = ['content', 'user', 'role', 'setting', 'extension', 'theme', 'navigation', 'schema', 'personal_data', 'mail'];

    /** An item's own properties, as its editor calls them */
    private const array PROPERTIES = ['title' => 'Title', 'slug' => 'Address', 'body' => 'Text', 'excerpt' => 'Summary', 'parent' => 'Parent', 'position' => 'Position', 'author' => 'Author', 'published_at' => 'Publish on', 'has_page' => 'Has its own page'];

    /** A person's */
    private const array PROFILE = ['display_name' => 'Name', 'email' => 'Email', 'username' => 'Username', 'attributes' => 'Other details'];

    /** Names that can't be found any more, counted */
    private const array GONE = [
        'permission' => '{count, plural, one {# permission this site no longer has} other {# permissions this site no longer has}}',
        'role' => '{count, plural, one {# role this site no longer has} other {# roles this site no longer has}}',
        'field' => '{count, plural, one {# field this site no longer has} other {# fields this site no longer has}}',
    ];

    public function __construct(
        private Permissions $permissions,
        private ContentTypeRegistry $types,
        private SettingsSchema $settings,
        private SettingsForm $form,
        private ContentLists $lists,
        private InstalledExtensions $installed,
        private StrictGrants $grants,
        private Labels $labels,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * A detail in words, or null when there are none for it.
     */
    public function said(AuditEntry $entry, string $name, mixed $value): ?string
    {
        $said = match (true) {
            !$this->isCore($entry) => $this->plain($value),
            \in_array($name, ['granted', 'revoked', 'abilities', 'ability'], true) => $this->names((array) $value, $this->ability(...), 'permission'),
            'user' === $entry->subjectType && \in_array($name, ['roles', 'added', 'removed'], true) => $this->names((array) $value, $this->role(...), 'role'),
            'changed' === $name && 'user' === $entry->subjectType => $this->names((array) $value, $this->profile(...), 'field'),
            'changed' === $name && 'content' === $entry->subjectType => $this->names((array) $value, fn (string $property): ?string => $this->property($entry, $property), 'field'),
            \in_array($name, ['from', 'to'], true) => $this->change($entry, $value),
            default => $this->plain($value),
        };

        // An ID that got here another way, e.g. as a setting's value
        return null === $said || 1 === preg_match('/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}/i', $said) ? null : $said;
    }

    /**
     * Whether core recorded it, so its details mean what core's mean.
     */
    public function isCore(AuditEntry $entry): bool
    {
        $owner = (string) strstr($entry->action, '.', true);

        return \in_array($owner, self::CORE, true) && !$this->installed->has($owner);
    }

    /**
     * Whether its values are secret now, also when they weren't as it was recorded.
     */
    public function isSecret(AuditEntry $entry): bool
    {
        return 'setting' === $entry->subjectType && null !== $entry->subjectId && $this->settings->has($entry->subjectId) && $this->settings->get($entry->subjectId)->sensitive;
    }

    public function ability(string $ability): ?string
    {
        return $this->permissions->has($ability) ? $this->labels->abilityName($ability) : null;
    }

    public function role(string $role): ?string
    {
        if ($this->permissions->hasRole($role)) {
            return $this->labels->role($role);
        }

        // The role single persons get a permission through is gone once nobody has it
        $ability = $this->grants->abilityFor($role);

        return null === $ability ? null : $this->labels->abilityName($ability);
    }

    private function profile(string $property): ?string
    {
        return isset(self::PROFILE[$property]) ? $this->translator->trans(self::PROFILE[$property], [], 'quire-admin') : null;
    }

    private function property(AuditEntry $entry, string $property): ?string
    {
        if (isset(self::PROPERTIES[$property])) {
            return $this->translator->trans(self::PROPERTIES[$property], [], 'quire-admin');
        }

        $field = str_starts_with($property, 'fields.') ? $this->type($entry)?->field(substr($property, 7)) : null;

        return match (true) {
            !$field instanceof FieldDefinition => null,
            null !== $field->label => $this->labels->owned($field->label, $field->owner),
            default => ucfirst(str_replace('_', ' ', $field->name)),
        };
    }

    private function type(AuditEntry $entry): ?ContentTypeDefinition
    {
        $type = $entry->details['type'] ?? null;

        return \is_string($type) && $this->types->has($type) ? $this->types->get($type) : null;
    }

    /**
     * What it was before or after.
     */
    private function change(AuditEntry $entry, mixed $value): ?string
    {
        return match ($entry->action) {
            'content.transitioned' => \is_string($value) ? $this->lists->statusLabel($value) : null,
            // The address and whether it has a page, by property
            'content.updated' => \is_array($value) ? implode(', ', array_filter(array_map($this->plain(...), $value), \is_string(...))) : null,
            'theme.changed' => $this->theme($value),
            'setting.changed' => $this->setting($entry, $value),
            default => $this->plain($value),
        };
    }

    private function theme(mixed $value): ?string
    {
        return match (true) {
            null === $value, '' === $value => $this->translator->trans('Quire\'s built-in templates', [], 'quire-admin'),
            \is_string($value) => ($this->installed->themes()[$value] ?? null)?->title,
            default => null,
        };
    }

    private function setting(AuditEntry $entry, mixed $value): ?string
    {
        if (null === $entry->subjectId || !$this->settings->has($entry->subjectId)) {
            return null;
        }

        $definition = $this->settings->get($entry->subjectId);

        return match (true) {
            // Whether it was set, and no more
            $definition->sensitive => $this->form->shown($definition, $value, short: true),
            // A choice, or a type the homepage listed, that's gone
            SettingType::Enum === $definition->type && null !== $value && !\in_array($value, $definition->choices, true),
            'site.homepage_listing' === $definition->key && \is_string($value) && '' !== $value && !$this->types->has($value) => null,
            // Of those, only the checks' levels are said in words
            \is_array($value) && !array_is_list($value) && ContentChecker::LEVELS_SETTING !== $definition->key => null,
            default => $this->form->shown($definition, $value, short: true),
        };
    }

    /**
     * The known names, then how many aren't.
     *
     * @param array<mixed>              $ids
     * @param \Closure(string): ?string $name
     * @param key-of<self::GONE>        $kind
     */
    private function names(array $ids, \Closure $name, string $kind): string
    {
        $names = array_map(static fn (mixed $id): ?string => \is_string($id) ? $name($id) : null, $ids);
        $known = array_values(array_unique(array_filter($names, \is_string(...))));
        $gone = \count(array_filter($names, \is_null(...)));

        return implode(', ', 0 === $gone ? $known : [...$known, $this->translator->trans(self::GONE[$kind], ['count' => $gone], 'quire-admin')]);
    }

    /**
     * Text and numbers as they are, yes or no, and a text by language, e.g. a picture's description.
     */
    private function plain(mixed $value): ?string
    {
        return match (true) {
            \is_bool($value) => $this->translator->trans($value ? 'Yes' : 'No', [], 'quire-admin'),
            null === $value, '' === $value => $this->translator->trans('not set', [], 'quire-admin'),
            \is_scalar($value) => (string) $value,
            !\is_array($value) || [] !== array_filter($value, static fn (mixed $item): bool => !\is_scalar($item)) => null,
            array_is_list($value) => implode(', ', array_map(static fn (mixed $item): string => \is_scalar($item) ? (string) $item : '', $value)),
            default => $this->byLanguage($value),
        };
    }

    /**
     * @param array<mixed> $texts
     */
    private function byLanguage(array $texts): ?string
    {
        $said = [];

        foreach ($texts as $locale => $text) {
            if (!\is_string($locale) || !\is_string($text) || !Locales::isCanonical($locale)) {
                return null;
            }

            $language = \Locale::getDisplayName($locale, $this->translator->getLocale());
            $said[] = 1 === \count($texts) || !\is_string($language) ? $text : $language.': '.$text;
        }

        return implode(' · ', $said);
    }
}
