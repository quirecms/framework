<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What a visitor sent, as each field's value: posted text turned into the field's type, checked as content
 * fields are, and what's wrong said in the visitor's terms.
 *
 * @internal
 */
final readonly class FormValidator
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    /**
     * @param array<mixed> $posted By field name
     *
     * @return array{values: array<string, mixed>, errors: array<string, string>, subject: ?string, entered: array<string, mixed>}
     *                                                                                                                             Values by field ID; errors and what was entered by field name
     */
    public function check(FormDefinition $form, array $posted): array
    {
        $values = [];
        $errors = [];
        $entered = [];
        $subject = null;
        // The values that passed, by field name: what a field asked only sometimes is decided by
        $passed = [];

        // Fields asked always first, so a condition can depend on a field that comes later in the form
        $fields = [...array_filter($form->fields, static fn (FormField $field): bool => null === $field->onlyWhen), ...array_filter($form->fields, static fn (FormField $field): bool => null !== $field->onlyWhen)];

        foreach ($fields as $field) {
            $definition = $field->definition;
            $raw = $posted[$definition->name] ?? null;
            // Shown again as sent, also when it isn't asked: fixing another field doesn't lose it
            $entered[$definition->name] = \is_string($raw) || \is_array($raw) ? $raw : null;

            // Not asked: neither checked nor kept. Nor when the field it depends on didn't pass.
            if (null !== $field->onlyWhen && !\in_array($passed[$field->onlyWhen['field']] ?? null, $field->onlyWhen['values'], true)) {
                continue;
            }

            $value = $this->coerce($definition->type, $raw);

            if (null === $value || ('bool' === $definition->type && false === $value && $definition->required)) {
                if ($definition->required) {
                    $errors[$definition->name] = $this->trans('bool' === $definition->type ? 'Tick this box to send the form.' : 'Fill in this field.');
                }

                continue;
            }

            $value = $definition->normalize($value);

            if (null !== $definition->validate($value)) {
                $errors[$definition->name] = $this->message($field, $value);

                continue;
            }

            $values[$field->id] = $value;
            $passed[$definition->name] = $value;

            if ($field->subject && \is_string($value)) {
                $subject = mb_strtolower($value);
            }
        }

        // In the form's order, as before
        $order = array_flip(array_map(static fn (FormField $field): string => $field->name(), $form->fields));
        uksort($errors, static fn (string $a, string $b): int => ($order[$a] ?? 0) <=> ($order[$b] ?? 0));
        uksort($entered, static fn (string $a, string $b): int => ($order[$a] ?? 0) <=> ($order[$b] ?? 0));

        return ['values' => $values, 'errors' => $errors, 'subject' => $subject, 'entered' => $entered];
    }

    /**
     * Posted text as the field's type; null when nothing was entered. A value that doesn't fit stays as it
     * came, for the check to report.
     */
    private function coerce(string $type, mixed $raw): mixed
    {
        if ('bool' === $type) {
            return \in_array($raw, ['1', 'on', 'true'], true);
        }

        if ('list' === $type) {
            $items = \is_array($raw) ? array_values(array_filter($raw, static fn (mixed $item): bool => \is_string($item) && '' !== trim($item))) : [];

            return [] === $items ? null : $items;
        }

        if (!\is_string($raw)) {
            return $raw ?? null;
        }

        $text = trim(str_replace("\r\n", "\n", $raw));

        return match (true) {
            '' === $text => null,
            'int' === $type && 1 === preg_match('/^-?\d{1,18}$/', $text) => (int) $text,
            'float' === $type && is_numeric($text) => (float) $text,
            'text' === $type => str_replace("\r\n", "\n", rtrim($raw)),
            default => $text,
        };
    }

    private function message(FormField $field, mixed $value): string
    {
        $definition = $field->definition;

        return match ($definition->type) {
            FormKind::EMAIL => $this->trans('Enter an email address, e.g. name@example.com.'),
            'string', 'text' => \is_string($value) && null !== $definition->maxLength && mb_strlen($value) > $definition->maxLength
                ? $this->trans('Use at most {max} characters (now {count}).', ['max' => $definition->maxLength, 'count' => mb_strlen($value)])
                : $this->trans('Check what you entered here.'),
            'int', 'float' => match (true) {
                !\is_int($value) && !\is_float($value) => $this->trans('int' === $definition->type ? 'Enter a whole number.' : 'Enter a number.'),
                null !== $definition->min && null !== $definition->max => $this->trans('Enter a number from {min} to {max}.', ['min' => $definition->min, 'max' => $definition->max]),
                null !== $definition->min => $this->trans('Enter a number of at least {min}.', ['min' => $definition->min]),
                default => $this->trans('Enter a number of at most {max}.', ['max' => $definition->max]),
            },
            'enum', 'list' => $this->trans('Choose from the options.'),
            'date' => $this->trans('Enter a date.'),
            'datetime' => $this->trans('Enter a date and a time.'),
            default => $this->trans('Check what you entered here.'),
        };
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function trans(string $message, array $parameters = []): string
    {
        return $this->translator->trans($message, $parameters, 'quire-forms');
    }
}
