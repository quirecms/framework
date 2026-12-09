<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

use Quire\Content\Field\FieldDefinition;
use Quire\Forms\EmailField;
use Quire\Forms\Extend\Form;
use Quire\Forms\FieldPrivacy;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The site's forms, as built.
 *
 * @internal
 */
final readonly class Forms
{
    /** Text fields without a length of their own take at most this many characters */
    public const int TEXT_MAX = 10_000;

    public const int STRING_MAX = 500;

    /**
     * @param list<array<string, mixed>> $declared
     */
    public function __construct(
        #[Autowire(param: Form::PARAMETER)]
        private array $declared = [],
    ) {
    }

    public function get(string $name): ?FormDefinition
    {
        foreach ($this->declared as $form) {
            if (($form['name'] ?? null) === $name) {
                return self::definition($form);
            }
        }

        return null;
    }

    /**
     * @return list<FormDefinition>
     */
    public function all(): array
    {
        return array_map(self::definition(...), $this->declared);
    }

    /**
     * @param array<string, mixed> $form As {@see Form} declared it
     */
    public static function definition(array $form): FormDefinition
    {
        $fields = [];

        foreach (\is_array($form['fields'] ?? null) ? $form['fields'] : [] as $field) {
            \assert(\is_array($field));
            $type = \is_string($field['type'] ?? null) ? $field['type'] : 'string';
            $maxLength = \is_int($field['maxLength'] ?? null) ? $field['maxLength'] : match ($type) {
                'text' => self::TEXT_MAX,
                'string' => self::STRING_MAX,
                default => null,
            };
            /** @var list<string> $choices */
            $choices = \is_array($field['choices'] ?? null) ? $field['choices'] : [];
            $min = $field['min'] ?? null;
            $max = $field['max'] ?? null;

            $fields[] = new FormField(
                \is_string($field['id'] ?? null) ? $field['id'] : '',
                new FieldDefinition(
                    \is_string($field['name'] ?? null) ? $field['name'] : '',
                    $type,
                    'quire-forms',
                    required: true === ($field['required'] ?? false),
                    choices: $choices,
                    min: \is_int($min) || \is_float($min) ? $min : null,
                    max: \is_int($max) || \is_float($max) ? $max : null,
                    maxLength: $maxLength,
                    label: \is_string($field['label'] ?? null) ? $field['label'] : null,
                    help: \is_string($field['help'] ?? null) ? $field['help'] : null,
                    typeClass: FormKind::EMAIL === $type ? EmailField::class : null,
                    id: \is_string($field['id'] ?? null) ? $field['id'] : null,
                ),
                FieldPrivacy::fromArray(\is_array($field['privacy'] ?? null) ? $field['privacy'] : []),
                true === ($field['subject'] ?? false),
                \is_string($field['optIn'] ?? null) ? $field['optIn'] : null,
                self::onlyWhen($field['onlyWhen'] ?? null),
            );
        }

        /** @var list<string> $notify */
        $notify = \is_array($form['notify'] ?? null) ? $form['notify'] : [];

        return new FormDefinition(
            \is_string($form['name'] ?? null) ? $form['name'] : '',
            \is_string($form['label'] ?? null) ? $form['label'] : '',
            \is_string($form['owner'] ?? null) ? $form['owner'] : '',
            \is_string($form['document'] ?? null) && '' !== $form['document'] ? $form['document'] : null,
            $fields,
            $notify,
            \is_string($form['confirmation'] ?? null) ? $form['confirmation'] : null,
            true === ($form['acknowledge'] ?? false),
            array_diff_key($form, ['owner' => true]),
            self::delivers($form['delivers'] ?? null),
        );
    }

    /**
     * @return array{field: string, values: list<string|bool>}|null
     */
    private static function onlyWhen(mixed $spec): ?array
    {
        if (!\is_array($spec) || 1 !== \count($spec) || !\is_string($field = array_key_first($spec)) || !\is_array($spec[$field])) {
            return null;
        }

        return ['field' => $field, 'values' => array_values(array_filter($spec[$field], static fn (mixed $v): bool => \is_string($v) || \is_bool($v)))];
    }

    /**
     * @return array{type: string, field: string}|null
     */
    private static function delivers(mixed $spec): ?array
    {
        if (!\is_array($spec) || !\is_string($spec['type'] ?? null) || !\is_string($spec['field'] ?? null)) {
            return null;
        }

        return ['type' => $spec['type'], 'field' => $spec['field']];
    }
}
