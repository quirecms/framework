<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Quire\Content\Field\FieldDefinition;

/**
 * Changes to the content types parameter, for a test's own registry: a field added, or one taken out for
 * it (as the admin renames a field). The parameter goes in untyped, since its shape in the dumped
 * container is the one of the build.
 */
final class ContentTypesParameter
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function with(mixed $types, string $type, FieldDefinition $field, ?string $instead = null): array
    {
        \assert(\is_array($types) && \is_array($types[$type] ?? null) && \is_array($types[$type]['fields'] ?? null));
        $fields = $types[$type]['fields'];
        unset($fields[$instead ?? $field->name]);
        $fields[$field->name] = $field->toArray();
        $types[$type]['fields'] = $fields;
        /** @var array<string, array<string, mixed>> $result */
        $result = $types;

        return $result;
    }
}
