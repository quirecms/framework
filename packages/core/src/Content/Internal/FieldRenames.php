<?php

declare(strict_types=1);

namespace Quire\Content\Internal;

use Quire\Content\Type\ContentTypeRegistry;

/**
 * Stored fields as their type now names them, while a renamed field's values move: the value under its
 * new name, or else under the first former name that has one; former names are dropped. So every write
 * of what was read stores the new name only.
 *
 * @internal
 */
final readonly class FieldRenames
{
    public function __construct(
        private ContentTypeRegistry $types,
    ) {
    }

    /**
     * @param array<string, mixed> $fields As stored
     *
     * @return array<string, mixed>
     */
    public function read(string $type, array $fields): array
    {
        if ([] === $fields || !$this->types->has($type)) {
            return $fields;
        }

        foreach ($this->types->get($type)->fields as $name => $field) {
            foreach ($field->formerly as $old) {
                if (\array_key_exists($old, $fields)) {
                    if (!\array_key_exists($name, $fields)) {
                        $fields[$name] = $fields[$old];
                    }

                    unset($fields[$old]);
                }
            }
        }

        return $fields;
    }
}
