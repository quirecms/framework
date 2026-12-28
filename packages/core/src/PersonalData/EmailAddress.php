<?php

declare(strict_types=1);

namespace Quire\PersonalData;

/**
 * An email address as a person's data is found by: trimmed, in Unicode NFC, in lowercase as a whole.
 * Local parts may be case-sensitive in theory, never in practice, so "Ada@Example.org" and
 * "ada@example.org" are the same person. Match it with lower(column) = the value.
 *
 * @experimental Until two packages besides core take part in personal data requests
 */
final readonly class EmailAddress implements \Stringable
{
    private function __construct(
        public string $value,
    ) {
    }

    /**
     * @throws \InvalidArgumentException when it isn't an email address
     */
    public static function parse(string $address): self
    {
        $value = trim($address);
        // Before it's normalized, which takes far longer the longer the text is: 254 characters are at most this many bytes
        $value = \strlen($value) > 254 * 4 ? false : \Normalizer::normalize($value, \Normalizer::FORM_C);

        if (!\is_string($value) || mb_strlen($value) > 254 || 1 !== preg_match('/^[^@\s\p{Cc}]+@[^@\s\p{Cc}]+\.[^@\s\p{Cc}]+$/u', $value)) {
            throw new \InvalidArgumentException('That isn\'t an email address.');
        }

        return new self(mb_strtolower($value));
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
