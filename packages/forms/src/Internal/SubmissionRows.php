<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

/**
 * A submission's values as text, each under its field's label, in the order of the form as it was sent.
 *
 * @internal
 */
final class SubmissionRows
{
    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $version The version's definition
     * @param array<string, mixed> $values  By field ID
     *
     * @return list<array{id: string, label: string, value: string}>
     */
    public static function of(array $version, array $values): array
    {
        $rows = [];

        foreach (Retention::fields($version) as $field) {
            if (\array_key_exists($field['id'], $values)) {
                $rows[] = ['id' => $field['id'], 'label' => \is_string($field['label'] ?? null) ? $field['label'] : '', 'value' => self::text($values[$field['id']])];
            }
        }

        return $rows;
    }

    public static function text(mixed $value): string
    {
        return match (true) {
            \is_bool($value) => $value ? '✓' : '✗',
            \is_array($value) => implode(', ', array_map(static fn (mixed $item): string => \is_scalar($item) ? (string) $item : '', $value)),
            \is_scalar($value) => (string) $value,
            default => '',
        };
    }
}
