<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

/**
 * A form as built: from code or from the admin's document.
 *
 * @internal
 */
final readonly class FormDefinition
{
    /**
     * @param list<FormField>                         $fields
     * @param list<string>                            $notify
     * @param array<mixed>                            $declared What it was declared with, for its version (see {@see Submissions})
     * @param array{type: string, field: string}|null $delivers The file it mails a link to, if it does
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $owner,
        public ?string $document,
        public array $fields,
        public array $notify,
        public ?string $confirmation,
        public bool $acknowledge,
        public array $declared,
        public ?array $delivers = null,
    ) {
    }

    public function subject(): ?FormField
    {
        foreach ($this->fields as $field) {
            if ($field->subject) {
                return $field;
            }
        }

        return null;
    }
}
