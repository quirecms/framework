<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

use Quire\Content\Field\FieldDefinition;
use Quire\Forms\FieldPrivacy;

/**
 * @internal
 */
final readonly class FormField
{
    public function __construct(
        public string $id,
        public FieldDefinition $definition,
        public FieldPrivacy $privacy,
        public bool $subject,
        /** The opt-in action it hands the address to when ticked, if it's an opt-in box */
        public ?string $optIn = null,
        /** @var array{field: string, values: list<string|bool>}|null Asked only when that field has one of these values */
        public ?array $onlyWhen = null,
    ) {
    }

    public function name(): string
    {
        return $this->definition->name;
    }

    public function label(): string
    {
        return (string) $this->definition->label;
    }
}
