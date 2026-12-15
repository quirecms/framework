<?php

declare(strict_types=1);

namespace Quire\Extend;

use Quire\Settings\SettingDefinition;
use Quire\Settings\SettingFormat;
use Quire\Settings\SettingsSchema;
use Quire\Settings\SettingType;

/**
 * Declares site settings that admins can change at runtime.
 *
 *     (new Extend\Settings())
 *         ->define('acme-reviews.require_approval', 'bool', true, label: 'Require approval')
 *         ->define('acme-reviews.per_page', 'int', 20)
 *         ->define('acme-reviews.sort', 'enum', 'newest', choices: ['newest', 'oldest']);
 *
 * Keys start with the extension's ID and a dot; a theme's start with "theme.", its ID and a dot, e.g.
 * "theme.acme-dark.accent". Read values with {@see \Quire\Settings\Settings}, and in templates with
 * quire_setting() when the setting is exposed. A theme's settings are always exposed.
 *
 * @api
 */
final class Settings implements ExtenderInterface
{
    private const string KEY_PATTERN = '/^[a-z0-9]+(?:[-_][a-z0-9]+)*(?:\.[a-z0-9]+(?:[-_][a-z0-9]+)*)+$/';

    /** @var list<array{key: string, type: SettingType|string, default: mixed, label: ?string, help: ?string, group: ?string, widget: ?string, choices: list<string|int>, nullable: bool, sensitive: bool, exposed: bool, phrase: ?string, value_labels: array<string, string>, ability: ?string, min: int|float|null, max: int|float|null, format: SettingFormat|string|null, only_when: array<string, list<string|int|bool>|null>, lowering: ?string, unlimited: ?string, synonyms: list<string>}> */
    private array $definitions = [];

    /**
     * @param SettingType|string                        $type        "string", "bool", "int", "float", "enum", "list" or "json"
     * @param list<string|int>                          $choices     Allowed values, for the "enum" type
     * @param string|null                               $widget      Hint for admin interfaces, e.g. "textarea" or "color"
     * @param bool                                      $sensitive   Hide the value in listings, e.g. for API keys
     * @param bool                                      $exposed     Let templates read it with quire_setting(), e.g. a footer text
     * @param string|null                               $phrase      The setting in a sentence of the settings document, with {value}, e.g. "Quantities are shown in {value} units."; for "int" also an ICU plural, with the part that says the value in square brackets in each form, e.g. "Reviews are kept {value, plural, one {[for # day]} other {[for # days]}}."
     * @param array<string, string>                     $valueLabels How values read in that sentence: by choice for "enum", "" for an empty "string", "on" and "off" for "bool", e.g. ["on" => "need a reviewer's approval", "off" => "go live when published"]
     * @param string|null                               $ability     An ability changing it takes, besides managing settings: for a setting another part of the admin owns, so managing settings isn't a way around it, e.g. "acme-shop.prices.manage"
     * @param int|float|null                            $min         The lowest value it can be set to, for "int" and "float". A lower one stored before stays in force
     * @param int|float|null                            $max         The highest, likewise
     * @param SettingFormat|string|null                 $format      What the text has to be, for "string": "email", "sender" or "url"
     * @param array<string, list<string|int|bool>|null> $onlyWhen    Other settings of yours, declared before it, and the values of each it says something with, e.g. ["acme-reviews.sort" => ["newest"]]; null for any value at all. Otherwise the admin doesn't show it
     * @param string|null                               $lowering    For "int": what lowering it deletes for good, and when, e.g. "Reviews older than {value, plural, one {# day} other {# days}} are deleted tonight.", with {value} for the new value. The admin shows it and asks first
     * @param string|null                               $unlimited   For "int", when 0 means no limit: the sentence then, with the part that says the value in square brackets, e.g. "Reviews are kept [forever]."
     * @param list<string>                              $synonyms    Other words people may search for it by, in English and translated like the label, e.g. ["noindex", "hide my site from google"]
     */
    public function define(
        string $key,
        SettingType|string $type,
        mixed $default,
        ?string $label = null,
        ?string $help = null,
        ?string $group = null,
        ?string $widget = null,
        array $choices = [],
        bool $nullable = false,
        bool $sensitive = false,
        bool $exposed = false,
        ?string $phrase = null,
        array $valueLabels = [],
        ?string $ability = null,
        int|float|null $min = null,
        int|float|null $max = null,
        SettingFormat|string|null $format = null,
        array $onlyWhen = [],
        ?string $lowering = null,
        ?string $unlimited = null,
        array $synonyms = [],
    ): self {
        $this->definitions[] = [
            'key' => $key,
            'type' => $type,
            'default' => $default,
            'label' => $label,
            'help' => $help,
            'group' => $group,
            'widget' => $widget,
            'choices' => $choices,
            'nullable' => $nullable,
            'sensitive' => $sensitive,
            'exposed' => $exposed,
            'phrase' => $phrase,
            'value_labels' => $valueLabels,
            'ability' => $ability,
            'min' => $min,
            'max' => $max,
            'format' => $format,
            'only_when' => $onlyWhen,
            'lowering' => $lowering,
            'unlimited' => $unlimited,
            'synonyms' => $synonyms,
        ];

        return $this;
    }

    /**
     * @internal What it declares, by key, with defaults, e.g. for previewing a theme
     *
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return array_column($this->definitions, 'default', 'key');
    }

    public function extend(ExtenderContext $context): void
    {
        $container = $context->container();
        $all = $container->getParameterBag()->all()[SettingsSchema::PARAMETER] ?? [];
        $all = \is_array($all) ? $all : [];

        foreach ($this->definitions as $definition) {
            $where = \sprintf('Extend\Settings::define("%s")', $definition['key']);
            $typeName = $definition['type'] instanceof SettingType ? $definition['type']->value : $definition['type'];
            $type = SettingType::tryFrom($typeName);

            if (null === $type) {
                throw $context->error($where, \sprintf('Unknown type "%s". Use one of: %s.', $typeName, implode(', ', array_map(static fn (SettingType $t): string => $t->value, SettingType::cases()))));
            }

            if (1 !== preg_match(self::KEY_PATTERN, $definition['key'])) {
                throw $context->error($where, 'Keys are lowercase words separated by dots, e.g. "acme-reviews.per_page".');
            }

            $prefixes = $this->ownedPrefixes($context);

            if (!array_any($prefixes, static fn (string $prefix): bool => str_starts_with($definition['key'], $prefix))) {
                throw $context->error($where, \sprintf('Keys declared here must start with "%s", so they can\'t clash with other extensions\' settings.', implode('" or "', $prefixes)));
            }

            if ($definition['exposed'] && $definition['sensitive']) {
                throw $context->error($where, 'Sensitive settings can\'t be exposed to templates.');
            }

            if (SettingType::Enum === $type && [] === $definition['choices']) {
                throw $context->error($where, 'Settings of type "enum" need a list of choices.');
            }

            $marked = static fn (string $sentence): bool => 1 === preg_match('/\[[^\[\]]+\]/', $sentence);

            if (null !== $definition['phrase'] && !str_contains($definition['phrase'], '{value}') && !(SettingType::Int === $type && str_contains($definition['phrase'], '{value, plural,') && $marked($definition['phrase']))) {
                throw $context->error($where, 'The phrase says where the value goes with {value}, e.g. "Quantities are shown in {value} units."');
            }

            $labelled = match ($type) {
                SettingType::Bool => ['on', 'off'],
                SettingType::Enum => array_map(strval(...), $definition['choices']),
                SettingType::String => [''],
                default => [],
            };

            if ([] !== array_diff(array_map(strval(...), array_keys($definition['value_labels'])), $labelled)) {
                throw $context->error($where, [] === $labelled || [''] === $labelled ? 'Only "enum" and "bool" settings have labels for their values, and "string" ones for "", when they\'re empty.' : \sprintf('Labels are for the values %s.', implode(', ', $labelled)));
            }

            if (SettingType::Enum !== $type && [] !== $definition['choices']) {
                throw $context->error($where, 'Choices only apply to settings of type "enum".');
            }

            if ((null !== $definition['min'] || null !== $definition['max']) && !\in_array($type, [SettingType::Int, SettingType::Float], true)) {
                throw $context->error($where, 'Only "int" and "float" settings have a lowest and a highest value.');
            }

            if (null !== $definition['min'] && null !== $definition['max'] && $definition['min'] > $definition['max']) {
                throw $context->error($where, \sprintf('The lowest value, %s, is above the highest, %s.', $definition['min'], $definition['max']));
            }

            if ((null !== $definition['lowering'] || null !== $definition['unlimited']) && (SettingType::Int !== $type || $definition['sensitive'])) {
                throw $context->error($where, 'Only "int" settings that aren\'t sensitive say what lowering them deletes, or that 0 means no limit.');
            }

            if (null !== $definition['unlimited'] && !$marked($definition['unlimited'])) {
                throw $context->error($where, 'The sentence for no limit marks the part that says the value with square brackets, e.g. "Reviews are kept [forever]."');
            }

            if (null !== $definition['unlimited'] && (($definition['min'] ?? 0) > 0 || ($definition['max'] ?? 0) < 0)) {
                throw $context->error($where, 'It says what 0 means, but can\'t be 0.');
            }

            if (!array_all($definition['synonyms'], static fn (string $synonym): bool => '' !== trim($synonym))) {
                throw $context->error($where, 'Synonyms are words or phrases, none of them empty, e.g. ["noindex", "hide my site from google"].');
            }

            $format = \is_string($definition['format']) ? SettingFormat::tryFrom($definition['format']) : $definition['format'];

            if (\is_string($definition['format']) && null === $format) {
                throw $context->error($where, \sprintf('Unknown format "%s". Use one of: %s.', $definition['format'], implode(', ', array_map(static fn (SettingFormat $f): string => $f->value, SettingFormat::cases()))));
            }

            if (null !== $format && SettingType::String !== $type) {
                throw $context->error($where, 'Only "string" settings have a format.');
            }

            foreach ($definition['only_when'] as $other => $values) {
                $declared = $all[$other] ?? null;

                if (!\is_array($declared) || $context->id !== ($declared['owner'] ?? null)) {
                    throw $context->error($where, \sprintf('It depends on "%s", which isn\'t a setting of yours declared before it.', $other));
                }

                /** @var array<string, mixed> $declared */
                $otherSetting = SettingDefinition::fromArray($declared);

                foreach ($values ?? [] as $value) {
                    $error = $otherSetting->validate($value);

                    if (null !== $error) {
                        throw $context->error($where, \sprintf('It depends on "%s" being %s, which it can\'t be: %s.', $other, json_encode($value, \JSON_THROW_ON_ERROR), $error));
                    }
                }
            }

            $setting = new SettingDefinition(
                key: $definition['key'],
                type: $type,
                default: $definition['default'],
                owner: $context->id,
                label: $definition['label'],
                help: $definition['help'],
                group: $definition['group'],
                widget: $definition['widget'],
                choices: $definition['choices'],
                nullable: $definition['nullable'],
                sensitive: $definition['sensitive'],
                // A theme's settings exist for its templates.
                exposed: $definition['exposed'] || $context->theme,
                phrase: $definition['phrase'],
                valueLabels: $definition['value_labels'],
                ability: $definition['ability'],
                min: $definition['min'],
                max: $definition['max'],
                format: $format,
                onlyWhen: $definition['only_when'],
                lowering: $definition['lowering'],
                unlimited: $definition['unlimited'],
                synonyms: array_values(array_unique(array_map(trim(...), $definition['synonyms']))),
            );

            $error = $setting->validate($definition['default']);

            if (null !== $error) {
                throw $context->error($where, \sprintf('The default value doesn\'t fit the setting: %s.', $error));
            }

            $error = null === $definition['default'] ? null : $setting->refusal($definition['default']);

            if (null !== $error) {
                throw $context->error($where, \sprintf('The default value doesn\'t fit the setting: %s', $error));
            }

            $existing = $all[$definition['key']] ?? null;

            if (\is_array($existing)) {
                throw $context->error($where, \sprintf('The setting is already declared by "%s".', \is_string($existing['owner'] ?? null) ? $existing['owner'] : 'another extension'));
            }

            $all[$definition['key']] = $setting->toArray();
        }

        $container->setParameter(SettingsSchema::PARAMETER, $all);
    }

    /**
     * @return list<string>
     */
    private function ownedPrefixes(ExtenderContext $context): array
    {
        return match (true) {
            ExtenderContext::CORE === $context->id => ['site.', 'quire.', 'theme.'],
            ExtenderContext::SITE === $context->id => ['custom.'],
            $context->theme => ['theme.'.$context->id.'.'],
            default => [$context->id.'.'],
        };
    }
}
