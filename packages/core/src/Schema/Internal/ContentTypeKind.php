<?php

declare(strict_types=1);

namespace Quire\Schema\Internal;

use Quire\Content\Field\FieldType;
use Quire\Content\Type\Capability;
use Quire\Extend\ContentType;
use Quire\Schema\SchemaField;
use Quire\Schema\SchemaKindInterface;

/**
 * Content types made in the admin:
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
final class ContentTypeKind implements SchemaKindInterface
{
    public const string NAME = 'content-type';

    /** Field types the admin may use: plain values. Others need a design of their own first (files, relations, JSON). */
    public const array FIELD_TYPES = [FieldType::String, FieldType::Text, FieldType::Int, FieldType::Float, FieldType::Bool, FieldType::Enum, FieldType::List, FieldType::Date, FieldType::DateTime];

    /** Names a field can't have: they're the item's own properties */
    public const array RESERVED_NAMES = ['id', 'type', 'title', 'slug', 'path', 'body', 'excerpt', 'status', 'author', 'author_id', 'parent', 'parent_id', 'position', 'locale', 'version', 'fields', 'published_at', 'created_at', 'updated_at', 'deleted_at'];

    public const array CAPABILITIES = [Capability::REVISIONS, Capability::SCHEDULING, Capability::EXCERPT, Capability::LISTABLE, Capability::SEARCHABLE, Capability::AUTHOR, Capability::HIERARCHICAL];

    public function name(): string
    {
        return self::NAME;
    }

    public function documentKeys(): array
    {
        return ['existing', 'label', 'plural', 'capabilities'];
    }

    public function fieldKeys(): array
    {
        return [];
    }

    public function fieldTypes(): array
    {
        return array_map(static fn (FieldType $type): string => $type->value, self::FIELD_TYPES);
    }

    public function reservedNames(): array
    {
        return self::RESERVED_NAMES;
    }

    public function problems(array $document, string $where): array
    {
        $existing = $document['existing'] ?? false;

        if (!\is_bool($existing)) {
            return [$where.': "existing" is true or false.'];
        }

        $problems = [];

        if ($existing) {
            foreach (['label', 'plural', 'capabilities'] as $key) {
                if (\array_key_exists($key, $document)) {
                    $problems[] = \sprintf('%s adds fields to a type registered elsewhere, so it has no "%s".', $where, $key);
                }
            }

            return $problems;
        }

        foreach (['label', 'plural'] as $key) {
            if (!AdminLayer::isText($document[$key] ?? null, 100)) {
                $problems[] = \sprintf('%s needs a "%s" of up to 100 characters.', $where, $key);
            }
        }

        $capabilities = $document['capabilities'] ?? [];

        if (!\is_array($capabilities) || !array_is_list($capabilities) || [] !== array_filter($capabilities, static fn (mixed $c): bool => !\in_array($c, self::CAPABILITIES, true))) {
            $problems[] = \sprintf('%s\'s capabilities are some of: %s.', $where, implode(', ', self::CAPABILITIES));
        }

        return $problems;
    }

    public function extenders(array $document): array
    {
        $name = \is_string($document['name'] ?? null) ? $document['name'] : '';

        if (true === ($document['existing'] ?? false)) {
            $type = ContentType::existing($name);
        } else {
            /** @var list<string> $capabilities */
            $capabilities = \is_array($document['capabilities'] ?? null) ? $document['capabilities'] : [];
            $type = new ContentType($name)
                ->label(\is_string($document['label'] ?? null) ? $document['label'] : '', \is_string($document['plural'] ?? null) ? $document['plural'] : null)
                ->capabilities(...$capabilities);
        }

        foreach (SchemaField::of($document) as $field) {
            if ($field->retired) {
                continue;
            }

            $type->field($field->name, $field->type, required: $field->required, choices: $field->choices, min: $field->min, max: $field->max, maxLength: $field->maxLength, label: $field->label, help: $field->help, id: $field->id);

            if ([] !== $field->formerly) {
                $type->formerly($field->name, $field->formerly);
            }
        }

        return [$type];
    }
}
