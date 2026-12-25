<?php

declare(strict_types=1);

namespace Quire\Content\Field;

/**
 * Checks, before it's saved, a value a person writes to fields of one type: the one place a rule such as
 * "a value may name only a file the item already uses, or that the person just uploaded" holds for every
 * path that writes on someone's behalf (the admin's editor, a builder, an API).
 *
 * Quire asks the guard of a field's type for each changed field of a write that names who makes it (the
 * command's actor, or a pending change's author). Writes without an actor are the operator's (console
 * commands, PHP code) and aren't checked. A refusal fails the write with the message, under the field.
 *
 * Field types keep no state, so the guard is a service of its own, registered by implementing this
 * interface:
 *
 *     final readonly class AttachmentGuard implements WrittenValueGuardInterface
 *     {
 *         public function fieldType(): string
 *         {
 *             return AttachmentField::class;
 *         }
 *
 *         public function prepare(array $values): void
 *         {
 *         }
 *
 *         public function refusal(FieldDefinition $field, mixed $new, mixed $current, ?string $contentId, string $actorId): ?string
 *         {
 *             return $this->attachments->mayUse($new, $actorId) ? null : 'Choose the file again.';
 *         }
 *     }
 *
 * @experimental
 */
interface WrittenValueGuardInterface
{
    /**
     * The field type whose values it checks.
     *
     * @return class-string<FieldTypeInterface>
     */
    public function fieldType(): string;

    /**
     * Called once for a write, in its transaction and before {@see refusal()}, with every changed value of
     * the type that isn't null: the place to lock rows the answers depend on, all of them in one order.
     *
     * @param list<array{FieldDefinition, mixed}> $values Fields and their new values
     */
    public function prepare(array $values): void;

    /**
     * Why the person may not write the value, in their language; null when they may.
     *
     * @param mixed       $new       The normalized value to save
     * @param mixed       $current   The value saved before, null for a new item
     * @param string|null $contentId The item's ID, null while it's created
     */
    public function refusal(FieldDefinition $field, mixed $new, mixed $current, ?string $contentId, string $actorId): ?string;
}
