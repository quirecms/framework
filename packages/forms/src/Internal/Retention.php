<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

/**
 * How long a submission's values are kept: for each field, the shorter of what the visitor was told (the
 * version it was sent with) and what the form says now. Shortening a field's retention so applies to what
 * was sent before; lengthening it never keeps a value longer than the visitor was told. A field the form
 * no longer has (removed, retired) keeps its version's.
 *
 * @internal
 */
final readonly class Retention
{
    public function __construct(private Forms $forms)
    {
    }

    /**
     * @param array<string, mixed> $version The version's definition
     *
     * @return array<string, int> Days, by field ID
     */
    public function days(array $version): array
    {
        $current = [];
        $name = \is_string($version['name'] ?? null) ? $version['name'] : '';

        foreach ($this->forms->get($name)->fields ?? [] as $field) {
            $current[$field->id] = $field->privacy->days;
        }

        $days = [];

        foreach (self::fields($version) as $field) {
            $privacy = \is_array($field['privacy'] ?? null) ? $field['privacy'] : [];
            $told = \is_int($privacy['retention_days'] ?? null) ? $privacy['retention_days'] : 1;
            $days[$field['id']] = min($told, $current[$field['id']] ?? $told);
        }

        return $days;
    }

    /**
     * The version's fields that have an ID.
     *
     * @param array<string, mixed> $version
     *
     * @return list<array{id: string, name?: mixed, type?: mixed, label?: mixed, subject?: mixed, privacy?: mixed}>
     */
    public static function fields(array $version): array
    {
        $fields = [];

        foreach (\is_array($version['fields'] ?? null) ? $version['fields'] : [] as $field) {
            if (\is_array($field) && \is_string($field['id'] ?? null) && '' !== $field['id']) {
                /* @var array<string, mixed>&array{id: string} $field */
                $fields[] = $field;
            }
        }

        return $fields;
    }
}
