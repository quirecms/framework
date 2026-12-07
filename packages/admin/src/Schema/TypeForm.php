<?php

declare(strict_types=1);

namespace Quire\Admin\Schema;

use Quire\Content\Field\FieldType;
use Quire\Schema\Internal\AdminLayer;
use Quire\Schema\Internal\ContentTypeKind;

/**
 * The content type editor's form: a schema document as form values, and the posted values as a document.
 *
 * The document it makes is checked like any other (as untrusted input, then by the build) when it's
 * applied. Values are only shaped here: numbers parsed, choices split, empty options left out.
 *
 * @internal
 */
final class TypeForm
{
    /** Rows of blank fields the form shows for adding fields */
    public const int BLANK_ROWS = 1;

    /** Options each field type shows in the form */
    public const array OPTIONS = [
        'string' => ['maxLength'],
        'text' => ['maxLength'],
        'int' => ['min', 'max'],
        'float' => ['min', 'max'],
        'enum' => ['choices'],
        'list' => ['maxLength'],
    ];

    /**
     * @return list<string>
     */
    public static function fieldTypes(): array
    {
        return array_map(static fn (FieldType $type): string => $type->value, ContentTypeKind::FIELD_TYPES);
    }

    /**
     * The form's values for a document, or for a new type when null.
     *
     * @param array<mixed>|null $document
     *
     * @return array{name: string, existing: bool, label: string, plural: string, capabilities: list<string>, fields: list<array{id: string, name: string, type: string, label: string, help: string, required: bool, retired: bool, choices: string, min: string, max: string, maxLength: string, formerly: list<string>}>}
     */
    public static function values(?array $document): array
    {
        $fields = array_values(array_map(self::fieldValues(...), array_filter((array) ($document['fields'] ?? []), \is_array(...))));

        return [
            'name' => self::text($document['name'] ?? ''),
            'existing' => true === ($document['existing'] ?? false),
            'label' => self::text($document['label'] ?? ''),
            'plural' => self::text($document['plural'] ?? ''),
            'capabilities' => array_values(array_filter((array) ($document['capabilities'] ?? []), \is_string(...))),
            'fields' => $fields,
        ];
    }

    /**
     * One field of a document as form values.
     *
     * @param array<mixed> $field
     *
     * @return array{id: string, name: string, type: string, label: string, help: string, required: bool, retired: bool, choices: string, min: string, max: string, maxLength: string, formerly: list<string>}
     */
    public static function fieldValues(array $field): array
    {
        $options = \is_array($field['options'] ?? null) ? $field['options'] : [];

        return [
            'id' => self::text($field['id'] ?? ''),
            'name' => self::text($field['name'] ?? ''),
            'type' => self::text($field['type'] ?? 'string'),
            'label' => self::text($field['label'] ?? ''),
            'help' => self::text($field['help'] ?? ''),
            'required' => true === ($field['required'] ?? false),
            'retired' => true === ($field['retired'] ?? false),
            'choices' => implode("\n", array_filter((array) ($options['choices'] ?? []), \is_string(...))),
            'min' => self::number($options['min'] ?? null),
            'max' => self::number($options['max'] ?? null),
            'maxLength' => self::number($options['maxLength'] ?? null),
            'formerly' => array_values(array_filter((array) ($field['formerly'] ?? []), \is_string(...))),
        ];
    }

    /**
     * The document the posted form describes.
     *
     * @param array<mixed>      $post     The request's body
     * @param array<mixed>|null $document The document being changed, or null for a new type
     *
     * @return array<string, mixed>
     */
    public static function document(array $post, ?array $document): array
    {
        $existing = true === ($document['existing'] ?? false);
        $result = [
            'quire-schema' => AdminLayer::FORMAT,
            'kind' => ContentTypeKind::NAME,
            'id' => \is_string($document['id'] ?? null) ? $document['id'] : self::uuid(),
            'name' => \is_string($document['name'] ?? null) ? $document['name'] : trim(self::text($post['name'] ?? '')),
        ];

        if ($existing) {
            $result['existing'] = true;
        } else {
            $result['label'] = trim(self::text($post['label'] ?? ''));
            $result['plural'] = trim(self::text($post['plural'] ?? ''));
            $result['capabilities'] = array_values(array_filter((array) ($post['capabilities'] ?? []), \is_string(...)));
        }

        $result['fields'] = self::fields($post, $document);

        return $result;
    }

    /**
     * The fields the posted rows describe, in their order.
     *
     * Fields keep their IDs, so a field whose name changed is renamed, its values kept. A row without a
     * name nor a label is left out; one without an ID is a new field and gets one. $extra adds a kind's
     * own keys to each field from its row.
     *
     * @param array<mixed>                                                              $post
     * @param array<mixed>|null                                                         $document
     * @param (\Closure(array<mixed>, array<string, mixed>): array<string, mixed>)|null $extra
     *
     * @return list<array<string, mixed>>
     */
    public static function fields(array $post, ?array $document, ?\Closure $extra = null): array
    {
        // Ids the document had: a posted ID it didn't have is someone else's, and makes a new field
        $known = [];

        foreach ((array) ($document['fields'] ?? []) as $field) {
            if (\is_array($field) && \is_string($field['id'] ?? null)) {
                $known[$field['id']] = $field;
            }
        }

        $rows = [];

        foreach ((array) ($post['fields'] ?? []) as $row) {
            if (!\is_array($row)) {
                continue;
            }

            $name = trim(self::text($row['name'] ?? ''));
            $label = trim(self::text($row['label'] ?? ''));

            if ('' === $name && '' === $label) {
                continue;
            }

            $id = self::text($row['id'] ?? '');
            $type = self::text($row['type'] ?? 'string');
            $field = [
                'id' => isset($known[$id]) ? $id : self::uuid(),
                'name' => $name,
                'type' => $type,
                'label' => $label,
                'help' => '' === trim(self::text($row['help'] ?? '')) ? null : trim(self::text($row['help'] ?? '')),
                'required' => '1' === ($row['required'] ?? null),
                'options' => self::options($type, $row),
            ];

            if ('1' === ($row['retired'] ?? null)) {
                $field['retired'] = true;
            }

            if ($extra instanceof \Closure) {
                $field = $extra($row, $field);
            }

            $rows[] = [is_numeric($row['order'] ?? null) ? (float) $row['order'] : \count($rows), \count($rows), $field];
        }

        usort($rows, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_column($rows, 2);
    }

    /**
     * @param array<mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function options(string $type, array $row): array
    {
        $options = [];

        foreach (self::OPTIONS[$type] ?? [] as $option) {
            $value = trim(self::text($row[$option] ?? ''));

            if ('' === $value) {
                continue;
            }

            $options[$option] = match ($option) {
                'choices' => array_values(array_filter(array_map(trim(...), explode("\n", str_replace("\r", "\n", $value))), static fn (string $choice): bool => '' !== $choice)),
                // Left as text when it isn't a number: the check names the option
                'maxLength' => 1 === preg_match('/^\d+$/', $value) ? (int) $value : $value,
                default => is_numeric($value) ? $value + 0 : $value,
            };
        }

        return $options;
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }

    private static function number(mixed $value): string
    {
        return \is_int($value) || \is_float($value) ? (string) $value : '';
    }

    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr(\ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = \chr(\ord($bytes[8]) & 0x3F | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
