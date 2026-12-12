<?php

declare(strict_types=1);

namespace Quire\Content\Type;

/**
 * How a type's items are versions of one another, e.g. a doc of each release: declared with
 * {@see \Quire\Extend\ContentType::versionedBy()}.
 *
 * @api
 *
 * @experimental Until a second extension uses it
 */
final readonly class Versioning
{
    /**
     * @param string       $field  The string field with an item's version, e.g. "version"
     * @param list<string> $of     The fields that are equal in versions of the same thing, e.g. ["product", "path"]
     * @param string       $newest The bool field that's on for the newest version, kept by the type's extension
     */
    public function __construct(
        public string $field,
        public array $of,
        public string $newest,
    ) {
    }

    /**
     * @internal
     *
     * @return array{field: string, of: list<string>, newest: string}
     */
    public function toArray(): array
    {
        return ['field' => $this->field, 'of' => $this->of, 'newest' => $this->newest];
    }

    /**
     * @internal
     *
     * @param array{field: string, of: list<string>, newest: string} $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data['field'], $data['of'], $data['newest']);
    }
}
