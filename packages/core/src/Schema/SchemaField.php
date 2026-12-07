<?php

declare(strict_types=1);

namespace Quire\Schema;

/**
 * A field of a document made in the admin, as the build reads it: for a kind's extenders
 * ({@see SchemaKindInterface::extenders()}). The document was checked first, so missing or ill-typed
 * values read as empty.
 *
 * @experimental until the form builder has shipped once
 */
final readonly class SchemaField
{
    /**
     * @param list<string> $choices
     * @param list<string> $formerly
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $type,
        public string $label,
        public ?string $help,
        public bool $required,
        public array $choices,
        public int|float|null $min,
        public int|float|null $max,
        public ?int $maxLength,
        public array $formerly,
        public bool $retired,
    ) {
    }

    /**
     * @param array<mixed> $field
     */
    public static function fromDocument(array $field): self
    {
        $options = \is_array($field['options'] ?? null) ? $field['options'] : [];
        $number = static fn (mixed $value): int|float|null => \is_int($value) || \is_float($value) ? $value : null;

        return new self(
            \is_string($field['id'] ?? null) ? $field['id'] : '',
            \is_string($field['name'] ?? null) ? $field['name'] : '',
            \is_string($field['type'] ?? null) ? $field['type'] : '',
            \is_string($field['label'] ?? null) ? $field['label'] : '',
            \is_string($field['help'] ?? null) ? $field['help'] : null,
            true === ($field['required'] ?? false),
            \is_array($options['choices'] ?? null) ? array_values(array_filter($options['choices'], \is_string(...))) : [],
            $number($options['min'] ?? null),
            $number($options['max'] ?? null),
            \is_int($options['maxLength'] ?? null) ? $options['maxLength'] : null,
            \is_array($field['formerly'] ?? null) ? array_values(array_filter($field['formerly'], \is_string(...))) : [],
            true === ($field['retired'] ?? false),
        );
    }

    /**
     * The fields of a document, in their order.
     *
     * @param array<string, mixed> $document
     *
     * @return list<self>
     */
    public static function of(array $document): array
    {
        $fields = \is_array($document['fields'] ?? null) ? $document['fields'] : [];

        return array_values(array_map(self::fromDocument(...), array_filter($fields, \is_array(...))));
    }
}
