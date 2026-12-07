<?php

declare(strict_types=1);

namespace Quire\Forms;

/**
 * What a form field's values are, what they're for, and how long they're kept: every field of a form says
 * so. Values are removed once their days are over, counted from when they were sent, and never kept longer
 * than visitors were told when they sent them.
 *
 *     ->field('email', 'quire-forms.email', 'Your email', privacy: FieldPrivacy::contact('To answer you', days: 365), subject: true)
 *     ->field('topic', 'enum', 'Topic', choices: ['Sales', 'Support'], privacy: FieldPrivacy::none(days: 730))
 *
 * @experimental until the form builder has shipped once
 */
final readonly class FieldPrivacy
{
    public const string NONE = 'none';

    public const string CONTACT = 'contact';

    public const string IDENTITY = 'identity';

    public const string SENSITIVE = 'sensitive';

    public const array CATEGORIES = [self::NONE, self::CONTACT, self::IDENTITY, self::SENSITIVE];

    public const int MAX_DAYS = 3650;

    private function __construct(
        public string $category,
        public ?string $purpose,
        public int $days,
    ) {
    }

    /**
     * Not about a person, e.g. a topic chosen from a list.
     */
    public static function none(int $days): self
    {
        return new self(self::NONE, null, $days);
    }

    /**
     * How to reach the person: an email address, a phone number.
     */
    public static function contact(string $purpose, int $days): self
    {
        return new self(self::CONTACT, $purpose, $days);
    }

    /**
     * Who the person is, or what they wrote: a name, an organization, a message.
     */
    public static function identity(string $purpose, int $days): self
    {
        return new self(self::IDENTITY, $purpose, $days);
    }

    /**
     * Health, beliefs, and the like: kept as briefly as possible.
     */
    public static function sensitive(string $purpose, int $days): self
    {
        return new self(self::SENSITIVE, $purpose, $days);
    }

    /**
     * Whether the values are about a person.
     */
    public function isPersonal(): bool
    {
        return self::NONE !== $this->category;
    }

    /**
     * @internal
     *
     * @return array{category: string, purpose: ?string, retention_days: int}
     */
    public function toArray(): array
    {
        return ['category' => $this->category, 'purpose' => $this->purpose, 'retention_days' => $this->days];
    }

    /**
     * What's wrong with a declaration as a document gives it, to follow the field's name ("… says what …"), or null.
     *
     * @internal
     */
    public static function problem(mixed $privacy): ?string
    {
        if (!\is_array($privacy) || [] !== array_diff(array_keys($privacy), ['category', 'purpose', 'retention_days'])) {
            return ' says what its values are, what they\'re for and how long they\'re kept ("privacy": {"category", "purpose", "retention_days"})';
        }

        $category = $privacy['category'] ?? null;
        $purpose = $privacy['purpose'] ?? null;
        $days = $privacy['retention_days'] ?? null;

        return match (true) {
            !\in_array($category, self::CATEGORIES, true) => \sprintf('\'s privacy category is one of: %s', implode(', ', self::CATEGORIES)),
            self::NONE !== $category && (!\is_string($purpose) || '' === trim($purpose) || mb_strlen($purpose) > 200) => ' says what its values are for, in up to 200 characters',
            null !== $purpose && !\is_string($purpose) => '\'s purpose is text',
            !\is_int($days) || $days < 1 || $days > self::MAX_DAYS => \sprintf(' keeps its values from 1 to %d days', self::MAX_DAYS),
            default => null,
        };
    }

    /**
     * @internal
     *
     * @param array<mixed> $privacy Checked by {@see problem()}
     */
    public static function fromArray(array $privacy): self
    {
        $purpose = \is_string($privacy['purpose'] ?? null) ? $privacy['purpose'] : null;

        return new self(\is_string($privacy['category'] ?? null) ? $privacy['category'] : self::NONE, $purpose, \is_int($privacy['retention_days'] ?? null) ? $privacy['retention_days'] : 1);
    }
}
