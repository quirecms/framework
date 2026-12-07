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

        foreach ($form->fields as $field) {
            $definition = $field->definition;
            $raw = $posted[$definition->name] ?? null;
            $value = $this->coerce($definition->type, $raw);
            $entered[$definition->name] = \is_string($raw) || \is_array($raw) ? $raw : null;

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

            if ($field->subject && \is_string($value)) {
                $subject = mb_strtolower($value);
            }
        }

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
