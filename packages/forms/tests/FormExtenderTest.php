<?php

declare(strict_types=1);

namespace Quire\Forms\Tests;

use PHPUnit\Framework\TestCase;
use Quire\Extend\ExtenderContext;
use Quire\Extend\ExtenderException;
use Quire\Forms\Extend\Form;
use Quire\Forms\FieldPrivacy;
use Quire\Schema\SchemaIds;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Declaring a form in code: what it's built as, and the forms refused, chiefly fields whose personal data
 * nobody could export or erase.
 */
final class FormExtenderTest extends TestCase
{
    private ContainerBuilder $container;

    #[\Override]
    protected function setUp(): void
    {
        $this->container = new ContainerBuilder();
    }

    public function testAFormIsDeclaredWithStableFieldIds(): void
    {
        $this->apply(new Form('contact')
            ->label('Contact')
            ->field('email', 'quire-forms.email', 'Email', required: true, privacy: FieldPrivacy::contact('To answer you', days: 90), subject: true)
            ->field('message', 'text', 'Message', privacy: FieldPrivacy::identity('To answer you', days: 30))
            ->notify(['office@example.test'])
            ->confirmation('Thanks!')
            ->acknowledge());

        $forms = $this->container->getParameter(Form::PARAMETER);
        self::assertIsArray($forms);
        self::assertCount(1, $forms);
        $form = $forms[0];
        self::assertIsArray($form);
        self::assertSame(['contact', 'Contact', 'acme', ['office@example.test'], 'Thanks!', true], [$form['name'], $form['label'], $form['owner'], $form['notify'], $form['confirmation'], $form['acknowledge']]);
        self::assertIsArray($form['fields']);
        $email = $form['fields'][0];
        self::assertIsArray($email);
        self::assertSame(SchemaIds::field('form', 'contact', 'email'), $email['id'], 'The same in every installation, so a renamed field keeps its values.');
        self::assertSame(['category' => 'contact', 'purpose' => 'To answer you', 'retention_days' => 90], $email['privacy']);
        self::assertTrue($email['subject']);
    }

    public function testFormsThatCantBeBuiltAreRefused(): void
    {
        $email = static fn (Form $form): Form => $form->field('email', 'quire-forms.email', 'Email', privacy: FieldPrivacy::contact('To answer you', days: 90), subject: true);

        foreach ([
            'starts with a lowercase letter' => new Form('Contact')->label('Contact'),
            'needs a label' => $email(new Form('contact')),
            '1 to 50 fields' => new Form('contact')->label('Contact'),
            'takes email addresses' => $email(new Form('contact')->label('Contact')->notify(['not an address'])),
            'Forms take no files' => new Form('contact')->label('Contact')->field('cv', 'file', 'CV', privacy: FieldPrivacy::none(days: 30)),
            'says what its values are for' => new Form('contact')->label('Contact')->field('email', 'quire-forms.email', 'Email', privacy: FieldPrivacy::contact(' ', days: 30), subject: true),
            'from 1 to 3650 days' => new Form('contact')->label('Contact')->field('note', 'string', 'Note', privacy: FieldPrivacy::none(days: 4000)),
            'is used once' => $email(new Form('contact')->label('Contact'))->field('email', 'string', 'Again', privacy: FieldPrivacy::none(days: 30)),
            'the subject is an email address' => new Form('contact')->label('Contact')->field('name', 'string', 'Name', privacy: FieldPrivacy::identity('To address you', days: 30), subject: true),
            'exactly one email field as its subject' => new Form('contact')->label('Contact')->field('name', 'string', 'Name', privacy: FieldPrivacy::identity('To address you', days: 30)),
            'the address the opt-in is for' => new Form('contact')->label('Contact')->optIn('news', 'quire-newsletter.subscribe', 'Send me the newsletter'),
            'opt-in action is an ID starting with its extension' => $email(new Form('contact')->label('Contact'))->optIn('news', 'subscribe', 'Send me the newsletter'),
        ] as $message => $form) {
            try {
                $this->apply($form);
                self::fail('Refused: '.$message);
            } catch (ExtenderException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testAFieldWithoutPersonalDataNeedsNoSubject(): void
    {
        $this->apply(new Form('poll')->label('Poll')->field('answer', 'enum', 'Answer', choices: ['Yes', 'No'], privacy: FieldPrivacy::none(days: 30)));

        self::assertCount(1, (array) $this->container->getParameter(Form::PARAMETER));
    }

    public function testANameIsDeclaredOnce(): void
    {
        $poll = static fn (): Form => new Form('poll')->label('Poll')->field('answer', 'enum', 'Answer', choices: ['Yes', 'No'], privacy: FieldPrivacy::none(days: 30));
        $this->apply($poll());

        $this->expectExceptionMessageIsOrContains('already declared by "acme"');
        $this->apply($poll());
    }

    private function apply(Form $form): void
    {
        $form->extend(new ExtenderContext('acme', __DIR__, $this->container, ['acme']));
    }
}
