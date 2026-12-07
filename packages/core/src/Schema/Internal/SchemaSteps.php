<?php

declare(strict_types=1);

namespace Quire\Schema\Internal;

/**
 * The data steps a schema change needs, and the documents that go with them.
 *
 * A field renamed in the admin keeps its ID. Applying the change records a rename step and gives the field
 * its former names, so the build reads values under any of them while they move (the data phase). Once
 * they've moved, a second revision drops the former names (the contract phase). A purge removes a retired
 * field's values the same way, and then the field.
 *
 * A step is a list entry of the revision that opened it: its action ("rename" or "purge"), the document's
 * kind and name and the field's ID, the names it moves from, the name it moves to (null for a purge), its
 * phase ("data", "contract", "done" or "cancelled") and how many rows it has changed so far.
 *
 * @phpstan-type Step array{action: string, kind: string, document: string, field: string, from: list<string>, to: ?string, phase: string, changed: int}
 *
 * @internal
 */
final class SchemaSteps
{
    public const string RENAME = 'rename';

    public const string PURGE = 'purge';

    /** Phases of a step that isn't finished: applies wait for it (see {@see SchemaRevisions::apply()}) */
    public const array OPEN = ['data', 'contract'];

    /**
     * The documents of a change, with the former names of its renamed fields set, and the steps it opens.
     *
     * Former names come from the head, never from the change: a field's "formerly" in submitted documents
     * is replaced.
     *
     * @param list<mixed> $head      The head's documents
     * @param list<mixed> $documents The change's documents, checked by {@see AdminLayer::problems()}
     *
     * @return array{list<mixed>, list<Step>}
     */
    public static function derive(array $head, array $documents): array
    {
        $before = self::fieldsById($head);
        $steps = [];

        foreach ($documents as $d => $document) {
            if (!\is_array($document) || !\is_array($document['fields'] ?? null) || !\is_string($document['name'] ?? null) || !\is_string($document['kind'] ?? null)) {
                continue;
            }

            foreach ($document['fields'] as $f => $field) {
                if (!\is_array($field) || !\is_string($field['id'] ?? null) || !\is_string($field['name'] ?? null)) {
                    continue;
                }

                $old = $before[$document['kind']][$document['name']][$field['id']] ?? null;
                $formerly = [];

                if (null !== $old) {
                    $formerly = $old['formerly'];

                    if ($old['name'] !== $field['name']) {
                        array_unshift($formerly, $old['name']);
                        $steps[] = ['action' => self::RENAME, 'kind' => $document['kind'], 'document' => $document['name'], 'field' => $field['id'], 'from' => [$old['name']], 'to' => $field['name'], 'phase' => 'data', 'changed' => 0];
                    }
                }

                $formerly = array_values(array_unique(array_diff($formerly, [$field['name']])));
                unset($field['formerly']);

                if ([] !== $formerly) {
                    $field['formerly'] = $formerly;
                }

                $document['fields'][$f] = $field;
            }

            $documents[$d] = $document;
        }

        return [$documents, $steps];
    }

    /**
     * The documents once the steps' data has moved: renamed fields without their former names, purged
     * fields gone.
     *
     * @param list<mixed> $documents
     * @param list<Step>  $steps
     *
     * @return list<mixed>
     */
    public static function contracted(array $documents, array $steps): array
    {
        foreach ($steps as $step) {
            foreach ($documents as $d => $document) {
                if (!\is_array($document) || ($document['kind'] ?? null) !== $step['kind'] || ($document['name'] ?? null) !== $step['document'] || !\is_array($document['fields'] ?? null)) {
                    continue;
                }

                $fields = [];

                foreach ($document['fields'] as $field) {
                    if (\is_array($field) && ($field['id'] ?? null) === $step['field']) {
                        if (self::PURGE === $step['action']) {
                            continue;
                        }

                        unset($field['formerly']);
                    }

                    $fields[] = $field;
                }

                $document['fields'] = $fields;
                $documents[$d] = $document;
            }
        }

        return $documents;
    }

    /**
     * Whether a change only undoes open renames: each renamed field back to the name it moves from, and
     * nothing else changed.
     *
     * @param list<mixed> $head      The head's documents
     * @param list<mixed> $documents The change's documents, as {@see derive()} returned them
     * @param list<Step>  $open      The open steps
     */
    public static function undoes(array $head, array $documents, array $open): bool
    {
        if ([] === $open || [] !== array_filter($open, static fn (array $step): bool => self::RENAME !== $step['action'])) {
            return false;
        }

        foreach ($open as $step) {
            $head = self::withField($head, $step['kind'], $step['document'], $step['field'], static function (array $field) use ($step): array {
                $field['name'] = $step['from'][0];
                $field['formerly'] = [(string) $step['to']];

                return $field;
            });
        }

        return self::canonical($head) === self::canonical($documents);
    }

    /**
     * The documents' fields by document kind, document name and field ID.
     *
     * @param list<mixed> $documents
     *
     * @return array<string, array<string, array<string, array{name: string, formerly: list<string>, retired: bool}>>>
     */
    public static function fieldsById(array $documents): array
    {
        $fields = [];

        foreach ($documents as $document) {
            if (!\is_array($document) || !\is_string($document['kind'] ?? null) || !\is_string($document['name'] ?? null) || !\is_array($document['fields'] ?? null)) {
                continue;
            }

            foreach ($document['fields'] as $field) {
                if (\is_array($field) && \is_string($field['id'] ?? null) && \is_string($field['name'] ?? null)) {
                    $formerly = \is_array($field['formerly'] ?? null) ? array_values(array_filter($field['formerly'], \is_string(...))) : [];
                    $fields[$document['kind']][$document['name']][$field['id']] = ['name' => $field['name'], 'formerly' => $formerly, 'retired' => true === ($field['retired'] ?? false)];
                }
            }
        }

        return $fields;
    }

    /**
     * @param list<mixed>                          $documents
     * @param \Closure(array<mixed>): array<mixed> $change
     *
     * @return list<mixed>
     */
    private static function withField(array $documents, string $kind, string $name, string $id, \Closure $change): array
    {
        foreach ($documents as $d => $document) {
            if (!\is_array($document) || ($document['kind'] ?? null) !== $kind || ($document['name'] ?? null) !== $name || !\is_array($document['fields'] ?? null)) {
                continue;
            }

            foreach ($document['fields'] as $f => $field) {
                if (\is_array($field) && ($field['id'] ?? null) === $id) {
                    $document['fields'][$f] = $change($field);
                }
            }

            $documents[$d] = $document;
        }

        return $documents;
    }

    /**
     * The documents as JSON with object keys sorted, so equal documents compare equal.
     */
    private static function canonical(mixed $value): string
    {
        $sort = static function (mixed $value) use (&$sort): mixed {
            if (!\is_array($value)) {
                return $value;
            }

            if (!array_is_list($value)) {
                ksort($value);
            }

            return array_map($sort, $value);
        };

        return json_encode($sort($value), \JSON_THROW_ON_ERROR);
    }
}
