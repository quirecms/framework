<?php

declare(strict_types=1);

namespace Quire\Forms\Tests;

use PHPUnit\Framework\TestCase;
use Quire\Extend\ExtenderContext;
use Quire\Forms\Extend\Form;
use Quire\Forms\Internal\FormKind;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A form made in the admin: what's wrong with its document, said where it is, and the form it's built as.
 */
final class FormKindTest extends TestCase
{
    public function testAGoodDocumentHasNoProblemsAndIsBuiltWithoutItsRetiredFields(): void
    {
        $kind = new FormKind();
        self::assertSame([], $kind->problems($this->document(), 'The form "rsvp"'));

        $container = new ContainerBuilder();
        foreach ($kind->extenders($this->document()) as $extender) {
            $extender->extend(new ExtenderContext('quire-forms', __DIR__, $container, ['quire-forms']));
        }

        /** @var list<array{document: string, fields: list<array{id: string, name: string}>}> $forms */
        $forms = $container->getParameter(Form::PARAMETER);
        self::assertSame('0199a0f0-0000-7000-8000-000000000001', $forms[0]['document']);
        self::assertSame(['email'], array_column($forms[0]['fields'], 'name'));
        self::assertSame('0199a0f0-0000-7000-8000-00000000000a', $forms[0]['fields'][0]['id'], 'Its ID from the document.');
    }

    public function testProblemsAreSaidWhereTheyAre(): void
    {
        $document = $this->document();
        $document['label'] = '';
        $document['notify'] = ['nope'];
        $document['acknowledge'] = 'yes';
        $document['fields'][0]['subject'] = false;
        $document['fields'][1]['privacy'] = ['category' => 'secret', 'retention_days' => 30];

        self::assertSame([
            'The form "rsvp" needs a "label" of up to 100 characters.',
            'The form "rsvp" mails its submissions to up to 10 email addresses ("notify").',
            'The form "rsvp": "acknowledge" is true or false.',
            'The form "rsvp", field 2\'s privacy category is one of: none, contact, identity, sensitive.',
            'The form "rsvp" has personal fields, so it marks exactly one email field as its subject: the address its values are exported and erased by.',
        ], new FormKind()->problems($document, 'The form "rsvp"'));
    }

    public function testAFormMadeInTheAdminCantAskAFieldOnlySometimes(): void
    {
        self::assertNotContains('onlyWhen', new FormKind()->fieldKeys(), 'Declared in code only, for now: the admin layer refuses keys it doesn\'t know.');
    }

    public function testARetiredFieldIsNoLongerTheSubject(): void
    {
        $document = $this->document();
        $document['fields'][1] = [...$document['fields'][1], 'type' => FormKind::EMAIL, 'subject' => true];

        self::assertSame([], new FormKind()->problems($document, 'The form "rsvp"'), 'Two subjects, but one is retired.');
    }

    /**
     * @return array{fields: list<array<string, mixed>>, label: string, notify: list<string>, acknowledge: mixed}&array<string, mixed>
     */
    private function document(): array
    {
        return [
            'kind' => 'form',
            'id' => '0199a0f0-0000-7000-8000-000000000001',
            'name' => 'rsvp',
            'label' => 'RSVP',
            'notify' => ['office@example.test'],
            'confirmation' => 'See you there!',
            'acknowledge' => false,
            'fields' => [
                ['id' => '0199a0f0-0000-7000-8000-00000000000a', 'name' => 'email', 'type' => FormKind::EMAIL, 'label' => 'Email', 'required' => true, 'privacy' => ['category' => 'contact', 'purpose' => 'To confirm', 'retention_days' => 60], 'subject' => true],
                ['id' => '0199a0f0-0000-7000-8000-00000000000b', 'name' => 'phone', 'type' => 'string', 'label' => 'Phone', 'retired' => true, 'privacy' => ['category' => 'contact', 'purpose' => 'To call', 'retention_days' => 60], 'subject' => false],
            ],
        ];
    }
}
