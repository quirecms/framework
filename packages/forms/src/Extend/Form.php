<?php

declare(strict_types=1);

namespace Quire\Forms\Extend;

use Quire\Extend\ExtenderContext;
use Quire\Extend\ExtenderInterface;
use Quire\Forms\FieldPrivacy;
use Quire\Forms\Internal\FormKind;
use Quire\Schema\SchemaIds;

/**
 * A form on the site, e.g. a contact form:
 *
 *     new Form('contact')
 *         ->label('Contact')
 *         ->field('email', 'quire-forms.email', 'Your email', required: true, privacy: FieldPrivacy::contact('To answer you', days: 365), subject: true)
 *         ->field('message', 'text', 'Message', required: true, maxLength: 5000, privacy: FieldPrivacy::identity('To answer you', days: 365))
 *         ->confirmation('Thanks! We answer within two working days.'),
 *
 * Put it in a page with [[form name=contact]], or in a theme with quire_form('contact'). Submissions are
 * mailed to the site (see the setting "quire-forms.notify_to") and listed in the admin.
 *
 * Fields hold plain values: text, numbers, yes or no, choices, lists, dates, and email addresses
 * ("quire-forms.email"). Each says what its values are and how long they're kept ({@see FieldPrivacy}).
 * A form with any personal field marks one email field as its subject: the address its values are
 * exported and erased by, when the person asks.
 *
 * Forms made in the admin are built the same way.
 *
 * @experimental until the form builder has shipped once
 */
final class Form implements ExtenderInterface
{
    /** @internal Parameter: list<Entry>, see {@see \Quire\Forms\Internal\Forms} */
    public const string PARAMETER = 'quire_forms.forms';

    public const int MAX_FIELDS = 50;

    private const string NAME = '/^[a-z][a-z0-9_]{0,63}$/';

    private ?string $label = null;

    /** @var list<array<string, mixed>> */
    private array $fields = [];

    /** @var list<string> */
    private array $notify = [];

    private ?string $confirmation = null;

    private bool $acknowledge = false;

    private ?string $document = null;

    /** @var array{type: string, field: string}|null */
    private ?array $delivers = null;

    public function __construct(private readonly string $name)
    {
    }

    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    /**
     * @param string                                $type     One of "string", "text", "int", "float", "bool", "enum", "list", "date", "datetime" or "quire-forms.email"
     * @param list<string>                          $choices  For "enum" and "list"
     * @param bool                                  $subject  The address the form's values are exported and erased by: one "quire-forms.email" field, when any field is personal
     * @param string|null                           $id       Its stable ID; code gets one from the form's and field's names
     * @param array<string, list<string|bool>>|null $onlyWhen Asked, checked and kept only when another field of the form has one of these
     *                                                        values, e.g. ['topic' => ['Pilot']]; otherwise what was sent for it is dropped.
     *                                                        `required` applies while it's asked. Experimental.
     */
    public function field(
        string $name,
        string $type,
        string $label,
        bool $required = false,
        ?string $help = null,
        array $choices = [],
        int|float|null $min = null,
        int|float|null $max = null,
        ?int $maxLength = null,
        ?FieldPrivacy $privacy = null,
        bool $subject = false,
        ?string $id = null,
        ?array $onlyWhen = null,
    ): self {
        $this->fields[] = [
            'id' => $id ?? SchemaIds::field(FormKind::NAME, $this->name, $name),
            'name' => $name,
            'type' => $type,
            'label' => $label,
            'help' => $help,
            'required' => $required,
            'choices' => $choices,
            'min' => $min,
            'max' => $max,
            'maxLength' => $maxLength,
            'privacy' => $privacy?->toArray(),
            'subject' => $subject,
            ...(null === $onlyWhen ? [] : ['onlyWhen' => $onlyWhen]),
        ];

        return $this;
    }

    /**
     * Where its submissions are mailed, instead of the setting "quire-forms.notify_to".
     *
     * @param list<string> $addresses
     */
    public function notify(array $addresses): self
    {
        $this->notify = $addresses;

        return $this;
    }

    /**
     * What the visitor reads once it's sent, in place of the form.
     */
    public function confirmation(string $text): self
    {
        $this->confirmation = $text;

        return $this;
    }

    /**
     * Also mails the visitor (its subject address) that it was sent: the confirmation and the site's name
     * only, never what they wrote, as nobody has checked the address is theirs.
     */
    public function acknowledge(bool $acknowledge = true): self
    {
        $this->acknowledge = $acknowledge;

        return $this;
    }

    /**
     * An unticked box that hands the visitor's address to another extension's action when ticked, e.g.
     * ->optIn('newsletter', 'quire-newsletter.subscribe', 'Also send me the newsletter'). It's never
     * ticked to start with and never required; the form needs a subject (the address). Its choice is kept
     * with the submission, under the version of the form the visitor saw. While no enabled extension
     * provides the action, the box isn't shown, and the site report says so.
     *
     * @param string      $action The action's ID (see {@see \Quire\Forms\OptInActionInterface})
     * @param string|null $hint   What the visitor agrees to, under the label
     */
    public function optIn(string $name, string $action, string $label, ?string $hint = null, ?FieldPrivacy $privacy = null): self
    {
        $this->field($name, 'bool', $label, help: $hint, privacy: $privacy ?? FieldPrivacy::none(days: 730));
        $this->fields[\count($this->fields) - 1]['optIn'] = $action;

        return $this;
    }

    /**
     * Mails the visitor a link to download an item's file, instead of mailing the site the submission.
     * The file is in a field of a content type that withholds it (ContentType::field(withheld: true, or
     * withheld: "<its bool field>" to choose per item, e.g. "Ask for an email before the PDF")), so it's
     * delivered only this way, and only on items where it's withheld. A template shows the form for one
     * item, with quire_form(name, {deliver: item}); the link goes to the address in the form's subject field.
     *
     * @param string $type  The content type, e.g. "publication"
     * @param string $field Its withheld file field, e.g. "pdf"
     */
    public function delivers(string $type, string $field): self
    {
        $this->delivers = ['type' => $type, 'field' => $field];

        return $this;
    }

    /**
     * @internal The ID of the admin's document it's built from
     */
    public function document(string $id): self
    {
        $this->document = $id;

        return $this;
    }

    public function extend(ExtenderContext $context): void
    {
        $where = \sprintf('Forms\Extend\Form("%s")', $this->name);
        /** @var list<array{name: string, owner: string}> $registered */
        $registered = $context->container()->getParameterBag()->all()[self::PARAMETER] ?? [];

        foreach ($registered as $form) {
            if ($form['name'] === $this->name) {
                throw $context->error($where, \sprintf('A form with this name is already declared by "%s".', $form['owner']));
            }
        }

        $problem = match (true) {
            1 !== preg_match(self::NAME, $this->name) => 'A form\'s name starts with a lowercase letter, then up to 63 lowercase letters, digits or underscores.',
            null === $this->label || '' === trim($this->label) => 'A form needs a label: call label().',
            [] === $this->fields || \count($this->fields) > self::MAX_FIELDS => \sprintf('A form has 1 to %d fields.', self::MAX_FIELDS),
            [] !== array_filter($this->notify, static fn (string $address): bool => false === filter_var($address, \FILTER_VALIDATE_EMAIL)) => 'notify() takes email addresses.',
            null !== $this->delivers && [] === array_filter($this->fields, static fn (array $field): bool => true === ($field['subject'] ?? false)) => 'A form that delivers a file mails the link to its subject: mark its email field subject: true.',
            default => $this->fieldsProblem($this->fields),
        };

        if (null !== $problem) {
            throw $context->error($where, $problem);
        }

        $context->appendToParameter(self::PARAMETER, [
            'name' => $this->name,
            'label' => $this->label,
            'owner' => $context->id,
            'document' => $this->document,
            'fields' => $this->fields,
            'notify' => $this->notify,
            'confirmation' => $this->confirmation,
            'acknowledge' => $this->acknowledge,
            'delivers' => $this->delivers,
        ]);
    }

    /**
     * @param list<array<string, mixed>> $fields
     */
    private function fieldsProblem(array $fields): ?string
    {
        $names = [];
        $personal = false;
        $subjects = 0;

        foreach ($fields as $field) {
            $at = \sprintf('The field "%s"', \is_string($field['name']) ? $field['name'] : '?');
            $privacy = $field['privacy'] ?? null;

            if (!\is_string($field['name']) || 1 !== preg_match(self::NAME, $field['name']) || isset($names[$field['name']])) {
                return $at.'\'s name starts with a lowercase letter, then up to 63 lowercase letters, digits or underscores, and is used once.';
            }

            $names[$field['name']] = true;

            if (!\in_array($field['type'], FormKind::FIELD_TYPES, true)) {
                return \sprintf('%s is of one of these types: %s. Forms take no files, links to items or JSON.', $at, implode(', ', FormKind::FIELD_TYPES));
            }

            if (null !== $problem = FieldPrivacy::problem($privacy)) {
                return $at.$problem.'.';
            }

            \assert(\is_array($privacy));
            $personal = $personal || FieldPrivacy::NONE !== $privacy['category'];

            if (isset($field['optIn']) && (!\is_string($field['optIn']) || 1 !== preg_match('/^[a-z][a-z0-9-]*\.[a-z][a-z0-9_.-]*$/', $field['optIn']))) {
                return $at.'\'s opt-in action is an ID starting with its extension\'s, e.g. "quire-newsletter.subscribe".';
            }

            if (true === $field['subject']) {
                if (FormKind::EMAIL !== $field['type']) {
                    return $at.' can\'t be the subject: the subject is an email address ("quire-forms.email").';
                }

                ++$subjects;
            }
        }

        if (null !== $problem = $this->onlyWhenProblem($fields)) {
            return $problem;
        }

        if (1 !== $subjects && [] !== array_filter($fields, static fn (array $field): bool => isset($field['optIn']))) {
            return 'A form with an opt-in marks one email field as its subject (subject: true): the address the opt-in is for.';
        }

        if ($personal && 1 !== $subjects) {
            return 'A form with personal fields marks exactly one email field as its subject (subject: true): the address its values are exported and erased by.';
        }

        if (!$personal && $subjects > 1) {
            return 'A form marks at most one field as its subject.';
        }

        return null;
    }

    /**
     * A field asked only when another has certain values names one other field of the form, of a type with
     * values to compare, which isn't itself asked only sometimes, and values that field can have.
     *
     * @param list<array<string, mixed>> $fields
     */
    private function onlyWhenProblem(array $fields): ?string
    {
        $byName = [];
        foreach ($fields as $field) {
            if (\is_string($field['name'])) {
                $byName[$field['name']] = $field;
            }
        }

        foreach ($fields as $field) {
            if (!\array_key_exists('onlyWhen', $field)) {
                continue;
            }
            $at = \sprintf('The field "%s"', \is_string($field['name']) ? $field['name'] : '?');
            $condition = $field['onlyWhen'];
            if (!\is_array($condition) || 1 !== \count($condition)) {
                return $at.' is asked only when one other field has certain values: onlyWhen: [\'<field>\' => [<values>]].';
            }
            $other = array_key_first($condition);
            $values = $condition[$other];
            $controller = \is_string($other) ? ($byName[$other] ?? null) : null;
            if (null === $controller || $other === $field['name']) {
                return \sprintf('%s is asked only when "%s" has certain values, but the form has no other field of that name.', $at, $other);
            }
            if (\array_key_exists('onlyWhen', $controller)) {
                return \sprintf('%s depends on "%s", which is itself asked only sometimes: a condition can\'t depend on another.', $at, $other);
            }
            if (!\in_array($controller['type'], ['enum', 'bool', 'string'], true)) {
                return \sprintf('%s depends on "%s", a field of type "%s": only "enum", "bool" and "string" fields have values to compare.', $at, $other, \is_string($controller['type']) ? $controller['type'] : '?');
            }
            if (!\is_array($values) || [] === $values || !array_is_list($values)) {
                return \sprintf('%s depends on "%s": list the values it\'s asked for, e.g. [\'%s\' => [\'...\']].', $at, $other, $other);
            }
            foreach ($values as $value) {
                $fits = match ($controller['type']) {
                    'bool' => \is_bool($value),
                    'enum' => \is_string($value) && \in_array($value, \is_array($controller['choices'] ?? null) ? $controller['choices'] : [], true),
                    default => \is_string($value),
                };
                if (!$fits) {
                    return \sprintf('%s depends on "%s" being %s, which isn\'t one of the values "%s" can have.', $at, $other, json_encode($value), $other);
                }
            }
        }

        return null;
    }
}
