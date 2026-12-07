<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

use Quire\Forms\Extend\Form;
use Quire\Forms\FieldPrivacy;
use Quire\Schema\SchemaField;
use Quire\Schema\SchemaKindInterface;

/**
 * Forms made in the admin:
 *
 *     {"quire-schema": 1, "kind": "form", "id": "<uuid>", "name": "contact", "label": "Contact",
 *      "notify": ["office@example.com"], "confirmation": "Thanks!", "acknowledge": false,
 *      "fields": [{"id": "<uuid>", "name": "email", "type": "quire-forms.email", "label": "Your email",
 *                  "required": true, "subject": true,
 *                  "privacy": {"category": "contact", "purpose": "To answer you", "retention_days": 365}}]}
 *
 * Built as {@see Form}, so the build checks it as it checks code.
 *
 * @internal
 */
final class FormKind implements SchemaKindInterface
{
    public const string NAME = 'form';

    public const string EMAIL = 'quire-forms.email';

    /** Plain values only: no files (anonymous uploads need a design of their own), links to items or JSON */
    public const array FIELD_TYPES = ['string', 'text', 'int', 'float', 'bool', 'enum', 'list', 'date', 'datetime', self::EMAIL];

    public const int MAX_NOTIFY = 10;

    public function name(): string
    {
        return self::NAME;
    }

    public function documentKeys(): array
    {
        return ['label', 'notify', 'confirmation', 'acknowledge'];
    }

    public function fieldKeys(): array
    {
        return ['privacy', 'subject'];
    }

    public function fieldTypes(): array
    {
        return self::FIELD_TYPES;
    }

    public function reservedNames(): array
    {
        return [];
    }

    public function problems(array $document, string $where): array
    {
        $problems = [];
        $label = $document['label'] ?? null;
        $notify = $document['notify'] ?? [];
        $confirmation = $document['confirmation'] ?? null;

        if (!\is_string($label) || '' === trim($label) || mb_strlen($label) > 100 || 1 === preg_match('/\p{Cc}/u', $label)) {
            $problems[] = $where.' needs a "label" of up to 100 characters.';
        }

        if (!\is_array($notify) || !array_is_list($notify) || \count($notify) > self::MAX_NOTIFY || [] !== array_filter($notify, static fn (mixed $address): bool => !\is_string($address) || false === filter_var($address, \FILTER_VALIDATE_EMAIL))) {
            $problems[] = \sprintf('%s mails its submissions to up to %d email addresses ("notify").', $where, self::MAX_NOTIFY);
        }

        if (null !== $confirmation && (!\is_string($confirmation) || mb_strlen($confirmation) > 1000 || 1 === preg_match('/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]/', $confirmation))) {
            $problems[] = $where.'\'s "confirmation" is text of up to 1000 characters.';
        }

        if (!\is_bool($document['acknowledge'] ?? false)) {
            $problems[] = $where.': "acknowledge" is true or false.';
        }

        $personal = false;
        $subjects = 0;

        foreach (\is_array($document['fields'] ?? null) ? $document['fields'] : [] as $i => $field) {
            if (!\is_array($field)) {
                continue;
            }

            $at = \sprintf('%s, field %d', $where, (int) $i + 1);

            if (null !== $problem = FieldPrivacy::problem($field['privacy'] ?? null)) {
                $problems[] = $at.$problem.'.';

                continue;
            }

            if (!\is_bool($field['subject'] ?? false)) {
                $problems[] = $at.': "subject" is true or false.';
            }

            // A retired field's values are kept as declared, but it's no longer the form's subject
            if (true === ($field['retired'] ?? false)) {
                continue;
            }

            \assert(\is_array($field['privacy']));
            $personal = $personal || FieldPrivacy::NONE !== $field['privacy']['category'];

            if (true === ($field['subject'] ?? false)) {
                if (self::EMAIL !== ($field['type'] ?? null)) {
                    $problems[] = $at.' can\'t be the subject: the subject is an email address ("quire-forms.email").';
                }

                ++$subjects;
            }
        }

        if ($personal && 1 !== $subjects) {
            $problems[] = $where.' has personal fields, so it marks exactly one email field as its subject: the address its values are exported and erased by.';
        } elseif (!$personal && $subjects > 1) {
            $problems[] = $where.' marks at most one field as its subject.';
        }

        return $problems;
    }

    public function extenders(array $document): array
    {
        $form = new Form(\is_string($document['name'] ?? null) ? $document['name'] : '')
            ->label(\is_string($document['label'] ?? null) ? $document['label'] : '')
            ->notify(\is_array($document['notify'] ?? null) ? array_values(array_filter($document['notify'], \is_string(...))) : [])
            ->acknowledge(true === ($document['acknowledge'] ?? false))
            ->document(\is_string($document['id'] ?? null) ? $document['id'] : '');

        if (\is_string($document['confirmation'] ?? null) && '' !== trim($document['confirmation'])) {
            $form->confirmation($document['confirmation']);
        }

        $raw = \is_array($document['fields'] ?? null) ? array_values(array_filter($document['fields'], \is_array(...))) : [];

        foreach (SchemaField::of($document) as $i => $field) {
            if ($field->retired) {
                continue;
            }

            $privacy = $raw[$i]['privacy'] ?? null;

            $form->field(
                $field->name,
                $field->type,
                $field->label,
                required: $field->required,
                help: $field->help,
                choices: $field->choices,
                min: $field->min,
                max: $field->max,
                maxLength: $field->maxLength,
                privacy: \is_array($privacy) ? FieldPrivacy::fromArray($privacy) : null,
                subject: true === ($raw[$i]['subject'] ?? false),
                id: $field->id,
            );
        }

        return [$form];
    }
}
