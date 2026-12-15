<?php

declare(strict_types=1);

namespace Quire\Content\Type;

use Quire\Content\Field\FieldDefinition;

/**
 * A group of a content type's fields, as admin forms show them, e.g. "Paper": its label, and the kinds of
 * item it applies to. Fields name their group (Extend\ContentType::field(group:)); a group declared with
 * Extend\ContentType::group() can say when it applies.
 *
 * It's presentation, and one rule: a required field of a group that doesn't apply to an item isn't
 * required of it. Its values are kept, checked and returned whatever the item's kind.
 *
 * @api
 */
final readonly class GroupDefinition
{
    /**
     * @param string                          $owner    ID of the extension that declared it, or "core"
     * @param array<string, list<string|int>> $onlyWhen The one enum field of the type, and the choices of it the group applies to; empty: always
     */
    public function __construct(
        public string $name,
        public string $owner,
        public ?string $label = null,
        public array $onlyWhen = [],
    ) {
    }

    /**
     * Whether the group applies to an item with these field values. An item whose kind is empty (no
     * value) gets no group with a condition: a type that wants a kind always set makes its field required.
     *
     * @param array<string, mixed> $values The item's fields
     */
    public function appliesTo(ContentTypeDefinition $type, array $values): bool
    {
        foreach ($this->onlyWhen as $name => $choices) {
            $kind = $type->field($name);
            $value = $values[$name] ?? null;

            if (!$kind instanceof FieldDefinition || null === $value || '' === $value) {
                return false;
            }

            $value = self::stored($kind, $value);

            return \in_array($value, array_map(static fn (string|int $choice): string|int|null => self::stored($kind, $choice), $choices), true);
        }

        return true;
    }

    /**
     * @internal
     *
     * @return array{name: string, owner: string, label: ?string, only_when: array<string, list<string|int>>}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'owner' => $this->owner, 'label' => $this->label, 'only_when' => $this->onlyWhen];
    }

    /**
     * @internal
     *
     * @param array{name: string, owner: string, label?: ?string, only_when?: array<string, list<string|int>>} $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data['name'], $data['owner'], $data['label'] ?? null, $data['only_when'] ?? []);
    }

    /**
     * A choice as an enum field stores it: choices that are all whole numbers are numbers, so "2" is 2.
     */
    private static function stored(FieldDefinition $kind, mixed $value): string|int|null
    {
        $numbers = [] !== $kind->choices && array_all($kind->choices, static fn (string|int $choice): bool => \is_int($choice));

        return match (true) {
            \is_int($value) => $numbers ? $value : (string) $value,
            \is_string($value) => $numbers && 1 === preg_match('/^-?\d{1,18}$/', $value) ? (int) $value : $value,
            default => null,
        };
    }
}
