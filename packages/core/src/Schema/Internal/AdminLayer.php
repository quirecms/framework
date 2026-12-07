<?php

declare(strict_types=1);

namespace Quire\Schema\Internal;

use Quire\Extend\ExtenderInterface;
use Quire\Schema\SchemaKindInterface;

/**
 * The schema made in the admin: documents read as untrusted input, and turned into the extenders code
 * uses, so the build checks them exactly as it checks code. It runs after the site's own extend.php.
 *
 * Every document is {"quire-schema": 1, "kind": "…", "id": "<uuid>", "name": "…", "fields": […], …}; its
 * kind ({@see SchemaKindInterface}, e.g. {@see ContentTypeKind}) says what else it holds and builds it.
 *
 * @internal
 */
final class AdminLayer
{
    public const int FORMAT = 1;

    /** Parameter: list of what's wrong with the admin's schema as built (documents left out); empty when nothing */
    public const string PROBLEMS_PARAMETER = 'quire.schema.problems';

    /** Parameter: the documents left out of the build, by ID: why, as in {@see PROBLEMS_PARAMETER} */
    public const string LEFT_OUT_PARAMETER = 'quire.schema.left_out';

    public const int MAX_DOCUMENTS = 100;

    public const int MAX_FIELDS = 100;

    public const int MAX_CHOICES = 200;

    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    private const string NAME = '/^[a-z][a-z0-9_]{0,63}$/';

    private const string KIND = '/^[a-z][a-z0-9-]{0,31}$/';

    private const array DOCUMENT_KEYS = ['quire-schema', 'kind', 'id', 'name', 'fields'];

    private const array FIELD_KEYS = ['id', 'name', 'type', 'label', 'help', 'required', 'options', 'formerly', 'retired'];

    private const array OPTIONS = ['choices', 'min', 'max', 'maxLength'];

    /**
     * What's wrong with the documents, as untrusted input: an empty list when they may be built.
     *
     * Checks the shape and the limits only; the build then checks them as it checks code (field types'
     * options, capabilities, conflicts with other types). A document of a kind that isn't registered gets
     * the checks every document gets, and is left out when built (see {@see leftOut()}).
     *
     * @param array<string, SchemaKindInterface> $kinds The registered kinds, by name
     *
     * @return list<string>
     */
    public static function problems(mixed $documents, array $kinds): array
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

            $kindName = $document['kind'] ?? null;

            if (!\is_string($kindName) || 1 !== preg_match(self::KIND, $kindName)) {
                $problems[] = \sprintf('%s needs a "kind".', $where);

                continue;
            }

            $kind = $kinds[$kindName] ?? null;

            if (self::FORMAT !== ($document['quire-schema'] ?? null)) {
                $problems[] = \sprintf('%s is in a format this version of Quire doesn\'t read ("quire-schema": %d).', $where, self::FORMAT);
            }

            $id = $document['id'] ?? null;
            $name = $document['name'] ?? null;

            if (!\is_string($id) || 1 !== preg_match(self::UUID, $id) || isset($ids[$id])) {
                $problems[] = $where.' needs an ID of its own (a UUID).';
            } else {
                $ids[$id] = true;
            }

            if (!\is_string($name) || 1 !== preg_match(self::NAME, $name) || isset($names[$kindName][$name])) {
                $problems[] = $where.'\'s name starts with a lowercase letter, then up to 63 lowercase letters, digits or underscores, and is used once.';
            } else {
                $names[$kindName][$name] = true;
                $where = \sprintf('"%s"', $name);
            }

            if (!$kind instanceof SchemaKindInterface) {
                // Not checked further: left out when built, its data kept for when the kind is back
                continue;
            }

            $unknown = array_diff(array_keys($document), [...self::DOCUMENT_KEYS, ...$kind->documentKeys()]);

            if ([] !== $unknown) {
                $problems[] = \sprintf('%s has keys Quire doesn\'t know: %s.', $where, implode(', ', $unknown));
            }

            /** @var array<string, mixed> $checked */
            $checked = $document;
            array_push($problems, ...$kind->problems($checked, $where), ...self::fieldProblems($where, $document['fields'] ?? null, $ids, $kind));
        }

        return $problems;
    }

    /**
     * What a build leaves out of documents that passed {@see problems()}: those of kinds no enabled
     * extension registers.
     *
     * @param list<array<string, mixed>>         $documents
     * @param array<string, SchemaKindInterface> $kinds
     *
     * @return array<int, string> Messages, by the document's index
     */
    public static function leftOut(array $documents, array $kinds): array
    {
        $left = [];

        foreach ($documents as $i => $document) {
            $kind = \is_string($document['kind'] ?? null) ? $document['kind'] : '';

            if (!isset($kinds[$kind])) {
                $left[$i] = \sprintf('"%s" is left out: it\'s a "%s", which no enabled extension provides.', \is_string($document['name'] ?? null) ? $document['name'] : '?', $kind);
            }
        }

        return $left;
    }

    /**
     * A document's extenders, from its kind. Call it on documents without {@see problems()} or
     * {@see leftOut()}.
     *
     * @param array<string, mixed>               $document
     * @param array<string, SchemaKindInterface> $kinds
     *
     * @return list<ExtenderInterface>
     */
    public static function extenders(array $document, array $kinds): array
    {
        $kind = $kinds[\is_string($document['kind'] ?? null) ? $document['kind'] : ''] ?? null;

        return $kind instanceof SchemaKindInterface ? $kind->extenders($document) : [];
    }

    /**
     * @param array<string, true> $ids IDs used so far, fields' included
     *
     * @return list<string>
     */
    private static function fieldProblems(string $where, mixed $fields, array &$ids, SchemaKindInterface $kind): array
    {
        if (!\is_array($fields) || !array_is_list($fields) || \count($fields) > self::MAX_FIELDS) {
            return [\sprintf('%s has a list of up to %d fields.', $where, self::MAX_FIELDS)];
        }

        $problems = [];
        $names = [];
        $types = $kind->fieldTypes();
        $keys = [...self::FIELD_KEYS, ...$kind->fieldKeys()];

        foreach ($fields as $i => $field) {
            $at = \sprintf('%s, field %d', $where, $i + 1);

            if (!\is_array($field)) {
                $problems[] = $at.' isn\'t an object.';

                continue;
            }

            $unknown = array_diff(array_keys($field), $keys);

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

            if (!\is_string($name) || 1 !== preg_match(self::NAME, $name) || isset($names[$name]) || \in_array($name, $kind->reservedNames(), true) || str_starts_with($name, 'quire')) {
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
    public static function isText(mixed $value, int $max): bool
    {
        return \is_string($value) && '' !== trim($value) && mb_strlen($value) <= $max && 1 === preg_match('//u', $value) && 0 === preg_match('/\p{Cc}/u', $value);
    }
}
