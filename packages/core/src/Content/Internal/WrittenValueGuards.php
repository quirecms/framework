<?php

declare(strict_types=1);

namespace Quire\Content\Internal;

use Quire\Content\Field\FieldDefinition;
use Quire\Content\Field\WrittenValueGuardInterface;
use Quire\Content\Revision\Internal\Values;
use Quire\Content\Type\ContentTypeDefinition;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The field types' guards, asked by every writer for changed fields of writes made on someone's behalf.
 *
 * @internal
 */
final readonly class WrittenValueGuards
{
    public const string TAG = 'quire.content.written_value_guard';

    /** @var array<class-string, list<WrittenValueGuardInterface>> */
    private array $byType;

    /**
     * @param iterable<WrittenValueGuardInterface> $guards
     */
    public function __construct(#[AutowireIterator(self::TAG)] iterable $guards)
    {
        $byType = [];

        foreach ($guards as $guard) {
            $byType[$guard->fieldType()][] = $guard;
        }

        $this->byType = $byType;
    }

    /**
     * Why the actor may not write the fields, keyed "fields.<name>"; none without an actor.
     *
     * @param array<string, mixed> $new     The fields to save
     * @param array<string, mixed> $current The fields saved before
     *
     * @return array<string, string>
     */
    public function violations(ContentTypeDefinition $type, array $new, array $current, ?string $contentId, ?string $actorId): array
    {
        if (null === $actorId || [] === $this->byType) {
            return [];
        }

        $violations = [];
        $changed = array_filter($type->fields, fn (FieldDefinition $field, string $name): bool => isset($this->byType[$field->typeClass]) && \array_key_exists($name, $new) && !Values::same($new[$name], $current[$name] ?? null), \ARRAY_FILTER_USE_BOTH);

        foreach ($this->byType as $typeClass => $guards) {
            $values = [];

            foreach ($changed as $name => $field) {
                if ($typeClass === $field->typeClass && null !== $new[$name]) {
                    $values[] = [$field, $new[$name]];
                }
            }

            if ([] !== $values) {
                array_walk($guards, static fn (WrittenValueGuardInterface $guard) => $guard->prepare($values));
            }
        }

        foreach ($changed as $name => $field) {
            foreach ($this->byType[$field->typeClass] as $guard) {
                if (null !== $refusal = $guard->refusal($field, $new[$name], $current[$name] ?? null, $contentId, $actorId)) {
                    $violations['fields.'.$name] = $refusal;

                    break;
                }
            }
        }

        return $violations;
    }
}
