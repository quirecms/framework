<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Admin;

use Quire\Admin\Schema\TypeForm;
use Quire\Forms\FieldPrivacy;
use Quire\Forms\Internal\FormKind;
use Quire\Schema\Internal\AdminLayer;

/**
 * The form builder's form: a form document as form values, and the posted values as a document.
 *
 * Fields are shaped as the content type editor shapes them; each adds what the form says about its
 * values (category, purpose, days kept) and whether it's the subject. The document is checked when
 * applied, as untrusted input and then by the build.
 *
 * @internal
 */
final class FormBuilderForm
{
    /** What a new field says about its values until changed: the safe default is "personal, kept a month" */
    public const array BLANK = ['category' => FieldPrivacy::CONTACT, 'purpose' => '', 'retention_days' => '30', 'subject' => false];

    /**
     * @param array<mixed>|null $document
     *
     * @return array{name: string, label: string, notify: string, confirmation: string, acknowledge: bool, fields: list<array<string, mixed>>}
     */
    public static function values(?array $document): array
    {
        $fields = [];

        foreach ((array) ($document['fields'] ?? []) as $field) {
            if (!\is_array($field)) {
                continue;
            }

            $privacy = \is_array($field['privacy'] ?? null) ? $field['privacy'] : [];
            $fields[] = TypeForm::fieldValues($field) + [
                'category' => \is_string($privacy['category'] ?? null) ? $privacy['category'] : FieldPrivacy::CONTACT,
                'purpose' => \is_string($privacy['purpose'] ?? null) ? $privacy['purpose'] : '',
                'retention_days' => \is_int($privacy['retention_days'] ?? null) ? (string) $privacy['retention_days'] : '',
                'subject' => true === ($field['subject'] ?? false),
            ];
        }

        return [
            'name' => self::text($document['name'] ?? ''),
            'label' => self::text($document['label'] ?? ''),
            'notify' => implode("\n", array_filter((array) ($document['notify'] ?? []), \is_string(...))),
            'confirmation' => self::text($document['confirmation'] ?? ''),
            'acknowledge' => true === ($document['acknowledge'] ?? false),
            'fields' => $fields,
        ];
    }

    /**
     * The document the posted form describes. The subject is one choice for the whole form (its row's
     * position), so at most one field is marked.
     *
     * @param array<mixed>      $post
     * @param array<mixed>|null $document
     *
     * @return array<string, mixed>
     */
    public static function document(array $post, ?array $document): array
    {
        $subject = self::text($post['subject'] ?? '');
        $rows = [];

        foreach ((array) ($post['fields'] ?? []) as $i => $row) {
            if (\is_array($row)) {
                $row['subject'] = (string) $i === $subject;
                $rows[] = $row;
            }
        }

        $addresses = preg_split('/[\s,;]+/', self::text($post['notify'] ?? ''));
        $notify = array_values(array_filter(false === $addresses ? [] : $addresses, static fn (string $address): bool => '' !== $address));
        $confirmation = trim(self::text($post['confirmation'] ?? ''));

        return [
            'quire-schema' => AdminLayer::FORMAT,
            'kind' => FormKind::NAME,
            'id' => \is_string($document['id'] ?? null) ? $document['id'] : TypeForm::uuid(),
            'name' => \is_string($document['name'] ?? null) ? $document['name'] : trim(self::text($post['name'] ?? '')),
            'label' => trim(self::text($post['label'] ?? '')),
            'notify' => $notify,
            'confirmation' => '' === $confirmation ? null : str_replace("\r\n", "\n", $confirmation),
            'acknowledge' => '1' === ($post['acknowledge'] ?? null),
            'fields' => TypeForm::fields(['fields' => $rows], $document, static function (array $row, array $field): array {
                $days = trim(self::text($row['retention_days'] ?? ''));
                $category = self::text($row['category'] ?? '');
                $purpose = trim(self::text($row['purpose'] ?? ''));
                $field['privacy'] = [
                    'category' => $category,
                    // Left as text when it isn't a number: the check names it
                    'retention_days' => 1 === preg_match('/^\d{1,9}$/', $days) ? (int) $days : $days,
                ];

                if (FieldPrivacy::NONE !== $category || '' !== $purpose) {
                    $field['privacy']['purpose'] = $purpose;
                }

                if (true === $row['subject']) {
                    $field['subject'] = true;
                }

                return $field;
            }),
        ];
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }
}
