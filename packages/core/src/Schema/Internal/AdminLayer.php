<?php

declare(strict_types=1);

namespace Quire\Schema\Internal;

use Quire\Content\Field\FieldType;
use Quire\Content\Type\Capability;
use Quire\Extend\ContentType;
use Quire\Extend\ExtenderInterface;

/**
 * The schema made in the admin: documents read as untrusted input, and turned into the extenders code
 * uses, so the build checks them exactly as it checks code. It runs after the site's own extend.php.
 *
 * A content-type document is
 *
 *     {"quire-schema": 1, "kind": "content-type", "id": "<uuid>", "name": "event", "existing": false,
 *      "label": "Event", "plural": "Events", "capabilities": ["listable"],
 *      "fields": [{"id": "<uuid>", "name": "venue", "type": "string", "label": "Venue", "help": null,
 *                  "required": false, "options": {"maxLength": 120}}]}
 *
 * With "existing": true it adds fields to a type registered elsewhere, and has no label, plural or
 * capabilities of its own.
 *
 * @internal
 */
final class AdminLayer
{
    public const int FORMAT = 1;

    /** Parameter: list of what's wrong with the admin's schema as built (documents left out); empty when nothing */
    public const string PROBLEMS_PARAMETER = 'quire.schema.problems';

    public const string KIND_CONTENT_TYPE = 'content-type';

    /** Field types the admin may use: plain values. Others need a design of their own first (files, relations, JSON). */
    public const array FIELD_TYPES = [FieldType::String, FieldType::Text, FieldType::Int, FieldType::Float, FieldType::Bool, FieldType::Enum, FieldType::List, FieldType::Date, FieldType::DateTime];

    /** Names a field can't have: they're the item's own properties, or read like Quire's */
    public const array RESERVED_NAMES = ['id', 'type', 'title', 'slug', 'path', 'body', 'excerpt', 'status', 'author', 'author_id', 'parent', 'parent_id', 'position', 'locale', 'version', 'fields', 'published_at', 'created_at', 'updated_at', 'deleted_at'];

    public const int MAX_DOCUMENTS = 100;

    public const int MAX_FIELDS = 100;

    public const int MAX_CHOICES = 200;

    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    private const string NAME = '/^[a-z][a-z0-9_]{0,63}$/';

    private const array CAPABILITIES = [Capability::REVISIONS, Capability::SCHEDULING, Capability::EXCERPT, Capability::LISTABLE, Capability::SEARCHABLE, Capability::AUTHOR, Capability::HIERARCHICAL];

    private const array OPTIONS = ['choices', 'min', 'max', 'maxLength'];

    /**
     * What's wrong with the documents, as untrusted input: an empty list when they may be built.
     *
     * Checks the shape and the limits only; the build then checks them as it checks code (field types'
     * options, capabilities, conflicts with other types).
     *
     * @return list<string>
     */
    public static function problems(mixed $documents): array
    {
        if (!\is_array($documents) || !array_is_list($documents)) {
            return ['The schema is a list of documents.'];
        }

        if (\count($documents) > self::MAX_DOCUMENTS) {
            return [\sprintf('At most %d documents.', self::MAX_DOCUMENTS)];
        }

        $problems = [];
        $ids = [];
        $names = [];

        foreach ($documents as $i => $document) {
            $where = \sprintf('Document %d', $i + 1);

            if (!\is_array($document)) {
                $problems[] = $where.' isn\'t an object.';

                continue;
            }

            $unknown = array_diff(array_keys($document), ['quire-schema', 'kind', 'id', 'name', 'existing', 'label', 'plural', 'capabilities', 'fields']);

            if ([] !== $unknown) {
                $problems[] = \sprintf('%s has keys Quire doesn\'t know: %s.', $where, implode(', ', $unknown));
            }

            if (self::FORMAT !== ($document['quire-schema'] ?? null)) {
                $problems[] = \sprintf('%s is in a format this version of Quire doesn\'t read ("quire-schema": %d).', $where, self::FORMAT);
            }

            if (self::KIND_CONTENT_TYPE !== ($document['kind'] ?? null)) {
                $problems[] = \sprintf('%s is of a kind Quire doesn\'t know.', $where);
            }

            $id = $document['id'] ?? null;
            $name = $document['name'] ?? null;
            $existing = $document['existing'] ?? false;

            if (!\is_string($id) || 1 !== preg_match(self::UUID, $id) || isset($ids[$id])) {
                $problems[] = $where.' needs an ID of its own (a UUID).';
            } else {
                $ids[$id] = true;
            }

            if (!\is_string($name) || 1 !== preg_match(self::NAME, $name) || isset($names[$name])) {
                $problems[] = $where.'\'s name starts with a lowercase letter, then up to 63 lowercase letters, digits or underscores, and is used once.';
            } else {
                $names[$name] = true;
                $where = \sprintf('"%s"', $name);
            }

            if (!\is_bool($existing)) {
                $problems[] = $where.': "existing" is true or false.';
            }

            if (true === $existing) {
                foreach (['label', 'plural', 'capabilities'] as $key) {
                    if (\array_key_exists($key, $document)) {
                        $problems[] = \sprintf('%s adds fields to a type registered elsewhere, so it has no "%s".', $where, $key);
                    }
                }
            } else {
                foreach (['label', 'plural'] as $key) {
                    if (!self::isText($document[$key] ?? null, 100)) {
                        $problems[] = \sprintf('%s needs a "%s" of up to 100 characters.', $where, $key);
                    }
                }

                $capabilities = $document['capabilities'] ?? [];

                if (!\is_array($capabilities) || !array_is_list($capabilities) || [] !== array_filter($capabilities, static fn (mixed $c): bool => !\in_array($c, self::CAPABILITIES, true))) {
                    $problems[] = \sprintf('%s\'s capabilities are some of: %s.', $where, implode(', ', self::CAPABILITIES));
                }
            }

            array_push($problems, ...self::fieldProblems($where, $document['fields'] ?? null, $ids));
        }

        return $problems;
    }

    /**
     * The documents as extenders, in their order. Call it on documents without {@see problems()}.
     *
     * @param list<array<string, mixed>> $documents
     *
     * @return list<ExtenderInterface>
     */
    public static function extenders(array $documents): array
    {
        $extenders = [];

        foreach ($documents as $document) {
            /** @var string $name */
            $name = $document['name'];

            if (true === ($document['existing'] ?? false)) {
                $type = ContentType::existing($name);
            } else {
                /** @var string $label */
                $label = $document['label'];
                /** @var string $plural */
                $plural = $document['plural'];
                /** @var list<string> $capabilities */
                $capabilities = $document['capabilities'] ?? [];
                $type = new ContentType($name)->label($label, $plural)->capabilities(...$capabilities);
            }

            /** @var list<array<string, mixed>> $fields */
            $fields = $document['fields'] ?? [];

            foreach ($fields as $field) {
                // Retired: not built, its values kept until they're purged or it's back
                if (true === ($field['retired'] ?? false)) {
                    continue;
                }

                /** @var array<string, mixed> $options */
                $options = $field['options'] ?? [];
                /** @var list<string> $choices */
                $choices = $options['choices'] ?? [];
                $min = $options['min'] ?? null;
                $max = $options['max'] ?? null;
                $maxLength = $options['maxLength'] ?? null;

                $type->field(
                    \is_string($field['name'] ?? null) ? $field['name'] : '',
                    \is_string($field['type'] ?? null) ? $field['type'] : '',
                    required: true === ($field['required'] ?? false),
                    choices: $choices,
                    min: \is_int($min) || \is_float($min) ? $min : null,
                    max: \is_int($max) || \is_float($max) ? $max : null,
                    maxLength: \is_int($maxLength) ? $maxLength : null,
                    label: \is_string($field['label'] ?? null) ? $field['label'] : null,
                    help: \is_string($field['help'] ?? null) ? $field['help'] : null,
                    id: \is_string($field['id'] ?? null) ? $field['id'] : null,
                );

                /** @var list<string> $formerly */
                $formerly = $field['formerly'] ?? [];

                if ([] !== $formerly && \is_string($field['name'] ?? null)) {
                    $type->formerly($field['name'], $formerly);
                }
            }

            $extenders[] = $type;
        }

        return $extenders;
    }

    /**
     * @param array<string, true> $ids IDs used so far, fields' included
     *
     * @return list<string>
     */
    private static function fieldProblems(string $where, mixed $fields, array &$ids): array
    {
        if (!\is_array($fields) || !array_is_list($fields) || \count($fields) > self::MAX_FIELDS) {
            return [\sprintf('%s has a list of up to %d fields.', $where, self::MAX_FIELDS)];
        }

        $problems = [];
        $names = [];
        $types = array_map(static fn (FieldType $type): string => $type->value, self::FIELD_TYPES);

        foreach ($fields as $i => $field) {
            $at = \sprintf('%s, field %d', $where, $i + 1);

            if (!\is_array($field)) {
                $problems[] = $at.' isn\'t an object.';

                continue;
            }

            $unknown = array_diff(array_keys($field), ['id', 'name', 'type', 'label', 'help', 'required', 'options', 'formerly', 'retired']);

            if ([] !== $unknown) {
                $problems[] = \sprintf('%s has keys Quire doesn\'t know: %s.', $at, implode(', ', $unknown));
            }

            $id = $field['id'] ?? null;
            $name = $field['name'] ?? null;

            if (!\is_string($id) || 1 !== preg_match(self::UUID, $id) || isset($ids[$id])) {
                $problems[] = $at.' needs an ID of its own (a UUID).';
            } else {
                $ids[$id] = true;
            }

            if (!\is_string($name) || 1 !== preg_match(self::NAME, $name) || isset($names[$name]) || \in_array($name, self::RESERVED_NAMES, true) || str_starts_with($name, 'quire')) {
                $problems[] = $at.'\'s name starts with a lowercase letter, then up to 63 lowercase letters, digits or underscores, is used once, and isn\'t one of the item\'s own properties.';
            } else {
                $names[$name] = true;
            }

            $formerly = $field['formerly'] ?? [];

            if (!\is_array($formerly) || !array_is_list($formerly) || \count($formerly) > 5 || [] !== array_filter($formerly, static fn (mixed $old): bool => !\is_string($old) || 1 !== preg_match(self::NAME, $old) || $old === $name)) {
                $problems[] = $at.'\'s former names are up to 5 field names other than its own.';
            }

            if (null !== ($field['retired'] ?? null) && !\is_bool($field['retired'])) {
                $problems[] = $at.'\'s "retired" is true or false.';
            }

            if (!\in_array($field['type'] ?? null, $types, true)) {
                $problems[] = \sprintf('%s is of one of these types: %s.', $at, implode(', ', $types));
            }

            if (!self::isText($field['label'] ?? null, 100)) {
                $problems[] = $at.' needs a label of up to 100 characters.';
            }

            if (null !== ($field['help'] ?? null) && !self::isText($field['help'], 500)) {
                $problems[] = $at.'\'s help is up to 500 characters.';
            }

            if (!\is_bool($field['required'] ?? false)) {
                $problems[] = $at.': "required" is true or false.';
            }

            array_push($problems, ...self::optionProblems($at, $field['options'] ?? []));
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private static function optionProblems(string $at, mixed $options): array
    {
        if (!\is_array($options) || ([] !== $options && array_is_list($options))) {
            return [$at.'\'s options are an object.'];
        }

        $problems = [];
        $unknown = array_diff(array_keys($options), self::OPTIONS);

        if ([] !== $unknown) {
            $problems[] = \sprintf('%s has options Quire doesn\'t know: %s.', $at, implode(', ', $unknown));
        }

        $choices = $options['choices'] ?? [];

        if (!\is_array($choices) || !array_is_list($choices) || \count($choices) > self::MAX_CHOICES || [] !== array_filter($choices, static fn (mixed $choice): bool => !self::isText($choice, 200))) {
            $problems[] = \sprintf('%s\'s choices are up to %d texts of up to 200 characters.', $at, self::MAX_CHOICES);
        }

        foreach (['min', 'max'] as $bound) {
            $value = $options[$bound] ?? null;

            if (null !== $value && (!\is_int($value) && !\is_float($value) || !is_finite((float) $value))) {
                $problems[] = \sprintf('%s\'s "%s" is a number.', $at, $bound);
            }
        }

        $maxLength = $options['maxLength'] ?? null;

        if (null !== $maxLength && (!\is_int($maxLength) || $maxLength < 1 || $maxLength > 100_000)) {
            $problems[] = $at.'\'s "maxLength" is a whole number from 1 to 100000.';
        }

        return $problems;
    }

    /**
     * Text people read: not empty, within the length, without control characters.
     */
    private static function isText(mixed $value, int $max): bool
    {
        return \is_string($value) && '' !== trim($value) && mb_strlen($value) <= $max && 1 === preg_match('//u', $value) && 0 === preg_match('/\p{Cc}/u', $value);
    }
}
