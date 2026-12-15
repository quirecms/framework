<?php

declare(strict_types=1);

namespace Quire\Settings;

/**
 * A declared setting: its type, default and how admin interfaces should present it.
 *
 * @api
 */
final readonly class SettingDefinition
{
    /**
     * @param string                                    $owner       ID of the extension that declared it, "core" or "site"
     * @param list<string|int>                          $choices     Allowed values for {@see SettingType::Enum}
     * @param bool                                      $sensitive   Hidden in listings, e.g. API keys
     * @param bool                                      $exposed     Readable by templates with quire_setting()
     * @param string|null                               $phrase      The setting in a sentence, with {value}, e.g. "This site is called {value}."; for a number also an
     *                                                               ICU plural, with the part that says the value in square brackets in each form
     * @param array<string, string>                     $valueLabels How values read in the sentence: by choice for "enum", "on" and "off" for "bool", "" for an empty "string"
     * @param string|null                               $ability     The ability changing it takes besides managing settings, for a setting another
     *                                                               part of the admin owns, e.g. the active theme ("quire.themes.manage")
     * @param string|null                               $contentType For core's settings of one content type: the type, whose name people read
     *                                                               next to $typeLabel ("Item URLs (Posts)"). Its label and help are core's texts.
     * @param string|null                               $typeLabel   The label without the type's name, e.g. "Item URLs"; $label stays the
     *                                                               English name in full ("URLs of posts"), for the CLI and the intent bar
     * @param int|float|null                            $min         The lowest value it can be set to, for numbers; one stored before stays in force
     * @param int|float|null                            $max         The highest, likewise
     * @param SettingFormat|null                        $format      What its text has to be, likewise
     * @param array<string, list<string|int|bool>|null> $onlyWhen    The settings it depends on, and the values of each it says something with; null for any value at all
     * @param string|null                               $lowering    What lowering a number deletes for good, with {value} for the new one: the admin asks first
     * @param string|null                               $unlimited   The sentence when the number is 0 and that means no limit, its value in square brackets, e.g. "Entries are kept [forever]."
     * @param list<string>                              $synonyms    Other words that find it, untranslated like the label, e.g. "noindex", "hide my site from google"
     */
    public function __construct(
        public string $key,
        public SettingType $type,
        public mixed $default,
        public string $owner,
        public ?string $label = null,
        public ?string $help = null,
        public ?string $group = null,
        public ?string $widget = null,
        public array $choices = [],
        public bool $nullable = false,
        public bool $sensitive = false,
        public bool $exposed = false,
        public ?string $phrase = null,
        public array $valueLabels = [],
        public ?string $ability = null,
        public ?string $contentType = null,
        public ?string $typeLabel = null,
        public int|float|null $min = null,
        public int|float|null $max = null,
        public ?SettingFormat $format = null,
        public array $onlyWhen = [],
        public ?string $lowering = null,
        public ?string $unlimited = null,
        public array $synonyms = [],
    ) {
    }

    /**
     * How a value reads in the setting's sentence, untranslated: its label, or null to show the value itself.
     */
    public function valueLabel(mixed $value): ?string
    {
        $key = match (true) {
            \is_bool($value) => $value ? 'on' : 'off',
            \is_string($value), \is_int($value) => (string) $value,
            null === $value => '',
            default => null,
        };

        return null === $key ? null : ($this->valueLabels[$key] ?? null);
    }

    /**
     * Whether going from one value to the other deletes something for good, as {@see $lowering} says: it's a lower
     * one. 0 is the highest of all where it means no limit (see {@see $unlimited}), otherwise the lowest.
     */
    public function lowers(mixed $from, mixed $to): bool
    {
        if (null === $this->lowering || !\is_int($from) || !\is_int($to)) {
            return false;
        }

        $kept = fn (int $value): int => 0 === $value && null !== $this->unlimited ? \PHP_INT_MAX : $value;

        return $kept($to) < $kept($from);
    }

    /**
     * Why $value isn't valid for this setting, or null when it is: its type, and an enum's choices. What's stored and
     * isn't valid falls back to the default; whether a valid value may be set now is {@see refusal()}.
     */
    public function validate(mixed $value): ?string
    {
        if (null === $value) {
            return $this->nullable ? null : 'the setting can\'t be empty (null)';
        }

        return $this->type->validate($value, $this->choices);
    }

    /**
     * Why the setting can't be set to $value, or null when it can: what {@see validate()} says, then its range and its
     * format. They're for new values only, so a site keeps what it had before one was declared.
     */
    public function refusal(mixed $value): ?string
    {
        $error = $this->validate($value);

        if (null !== $error) {
            return \sprintf('%s, got %s.', $error, get_debug_type($value));
        }

        if ((\is_int($value) || \is_float($value)) && ((null !== $this->min && $value < $this->min) || (null !== $this->max && $value > $this->max))) {
            return \sprintf('%s, got %s.', match (true) {
                null === $this->max => \sprintf('expected %s or more', $this->min),
                null === $this->min => \sprintf('expected %s or less', $this->max),
                default => \sprintf('expected a number from %s to %s', $this->min, $this->max),
            }, $value);
        }

        // Empty is "not set" where that's the default.
        return \is_string($value) && $this->format instanceof SettingFormat && ('' !== $value || '' !== $this->default) ? $this->format->refusal($value) : null;
    }

    /**
     * Name of the environment variable that overrides this setting:
     * "acme-reviews.per_page" becomes QUIRE_SETTING__ACME_REVIEWS__PER_PAGE.
     */
    public function environmentVariable(): string
    {
        return 'QUIRE_SETTING__'.strtoupper(str_replace(['.', '-'], ['__', '_'], $this->key));
    }

    /**
     * @internal Compiled into the container as a parameter
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'type' => $this->type->value,
            'default' => $this->default,
            'owner' => $this->owner,
            'label' => $this->label,
            'help' => $this->help,
            'group' => $this->group,
            'widget' => $this->widget,
            'choices' => $this->choices,
            'nullable' => $this->nullable,
            'sensitive' => $this->sensitive,
            'exposed' => $this->exposed,
            'phrase' => $this->phrase,
            'value_labels' => $this->valueLabels,
            'ability' => $this->ability,
            'content_type' => $this->contentType,
            'type_label' => $this->typeLabel,
            'min' => $this->min,
            'max' => $this->max,
            'format' => $this->format?->value,
            'only_when' => $this->onlyWhen,
            'lowering' => $this->lowering,
            'unlimited' => $this->unlimited,
            'synonyms' => $this->synonyms,
        ];
    }

    /**
     * @internal
     *
     * @param array<string, mixed> $data As produced by {@see toArray()}
     */
    public static function fromArray(array $data): self
    {
        /** @var array{key: string, type: string, default: mixed, owner: string, label: ?string, help: ?string, group: ?string, widget: ?string, choices: list<string|int>, nullable: bool, sensitive: bool, exposed?: bool, phrase?: ?string, value_labels?: array<string, string>, ability?: ?string, content_type?: ?string, type_label?: ?string, min?: int|float|null, max?: int|float|null, format?: ?string, only_when?: array<string, list<string|int|bool>|null>, lowering?: ?string, unlimited?: ?string, synonyms?: list<string>} $definition */
        $definition = $data;

        return new self(
            key: $definition['key'],
            type: SettingType::from($definition['type']),
            default: $definition['default'],
            owner: $definition['owner'],
            label: $definition['label'],
            help: $definition['help'],
            group: $definition['group'],
            widget: $definition['widget'],
            choices: $definition['choices'],
            nullable: $definition['nullable'],
            sensitive: $definition['sensitive'],
            exposed: $definition['exposed'] ?? false,
            phrase: $definition['phrase'] ?? null,
            valueLabels: $definition['value_labels'] ?? [],
            ability: $definition['ability'] ?? null,
            contentType: $definition['content_type'] ?? null,
            typeLabel: $definition['type_label'] ?? null,
            min: $definition['min'] ?? null,
            max: $definition['max'] ?? null,
            format: SettingFormat::tryFrom($definition['format'] ?? ''),
            onlyWhen: $definition['only_when'] ?? [],
            lowering: $definition['lowering'] ?? null,
            unlimited: $definition['unlimited'] ?? null,
            synonyms: $definition['synonyms'] ?? [],
        );
    }
}
