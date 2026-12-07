<?php

declare(strict_types=1);

namespace Quire\Forms;

use Quire\Content\Field\AbstractFieldType;
use Quire\Content\Field\FieldDefinition;

/**
 * An email address ("quire-forms.email"): trimmed, its domain lowercased, at most 254 characters.
 *
 * @experimental until the form builder has shipped once
 */
final class EmailField extends AbstractFieldType
{
    public const int MAX = 254;

    public function normalize(mixed $value, FieldDefinition $field): mixed
    {
        if (!\is_string($value)) {
            return $value;
        }

        $value = trim($value);
        $at = strrpos($value, '@');

        return false === $at ? $value : substr($value, 0, $at).'@'.strtolower(substr($value, $at + 1));
    }

    public function validate(mixed $value, FieldDefinition $field): ?string
    {
        return match (true) {
            !\is_string($value) => 'Expected text.',
            \strlen($value) > self::MAX || false === filter_var($value, \FILTER_VALIDATE_EMAIL) || 1 === preg_match('/[\r\n]/', $value) => 'Expected an email address.',
            default => null,
        };
    }

    public function expected(FieldDefinition $field): string
    {
        return 'an email address';
    }

    public function widget(FieldDefinition $field): string
    {
        return 'text';
    }
}
