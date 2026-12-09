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
            '"subject" has certain values, but the form has no other field' => $this->pilot(['subject' => ['Pilot']]),
            '"topic" has certain values, but the form has no other field' => new Form('contact')->label('Contact')->field('topic', 'enum', 'Topic', choices: ['A'], privacy: FieldPrivacy::none(days: 30), onlyWhen: ['topic' => ['A']]),
            'one other field has certain values' => $this->pilot(['topic' => ['Pilot'], 'email' => ['x']]),
            'itself asked only sometimes' => $this->pilot(['topic' => ['Pilot']])->field('team', 'string', 'Team', privacy: FieldPrivacy::none(days: 30), onlyWhen: ['role' => ['A plant']]),
            'only "enum", "bool" and "string" fields' => new Form('contact')->label('Contact')->field('seats', 'int', 'Seats', privacy: FieldPrivacy::none(days: 30))->field('role', 'string', 'Role', privacy: FieldPrivacy::none(days: 30), onlyWhen: ['seats' => ['1']]),
            'list the values it\'s asked for' => $this->pilot(['topic' => []]),
            'isn\'t one of the values "topic" can have' => $this->pilot(['topic' => ['Beta']]),
            'isn\'t one of the values "agree" can have' => new Form('contact')->label('Contact')->field('agree', 'bool', 'Agree', privacy: FieldPrivacy::none(days: 30))->field('why', 'string', 'Why', privacy: FieldPrivacy::none(days: 30), onlyWhen: ['agree' => ['yes']]),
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

    public function testAFieldAskedOnlySometimesKeepsItsCondition(): void
    {
        $this->apply($this->pilot(['topic' => ['Pilot']]));

        $forms = (array) $this->container->getParameter(Form::PARAMETER);
        $form = $forms[0];
        self::assertIsArray($form);
        self::assertIsArray($form['fields']);
        $role = $form['fields'][1];
        self::assertIsArray($role);
        self::assertSame(['topic' => ['Pilot']], $role['onlyWhen']);
        self::assertTrue($role['required'], 'Required while it\'s asked.');
        $topic = $form['fields'][0];
        self::assertIsArray($topic);
        self::assertArrayNotHasKey('onlyWhen', $topic, 'A field asked always stores nothing new, so older definitions read the same.');
    }

    /**
     * @param array<string, list<string|bool>> $onlyWhen
     */
    private function pilot(array $onlyWhen): Form
    {
        return new Form('contact')->label('Contact')
            ->field('topic', 'enum', 'Topic', choices: ['Pilot', 'Other'], privacy: FieldPrivacy::none(days: 30))
            ->field('role', 'enum', 'Role', required: true, choices: ['A plant'], privacy: FieldPrivacy::none(days: 30), onlyWhen: $onlyWhen);
    }

    private function apply(Form $form): void
    {
        $form->extend(new ExtenderContext('acme', __DIR__, $this->container, ['acme']));
    }
}
