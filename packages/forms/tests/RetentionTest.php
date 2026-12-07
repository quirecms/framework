<?php

declare(strict_types=1);

namespace Quire\Forms\Tests;

use Quire\Forms\Internal\FormDefinition;
use Quire\Forms\Internal\Forms;
use Quire\Forms\Internal\FormSubmissionsParticipant;
use Quire\Forms\Internal\Submissions;
use Quire\Forms\Job\PruneSubmissions;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Submitted values are kept no longer than the visitor was told, nor than the form says now; and a
 * purged field's values go from every version's submissions.
 */
final class RetentionTest extends ExtensionTestCase
{
    use ClockSensitiveTrait;

    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-fixture-pages', 'quire-forms', 'quire-fixture-forms'];

    private MockClock $clock;

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $clock = self::mockTime(new \DateTimeImmutable('2026-12-09 10:00:00+00:00'));
        \assert($clock instanceof MockClock);
        $this->clock = $clock;
    }

    public function testEachValueIsKeptTheShorterOfWhatTheVisitorWasToldAndWhatTheFormSaysNow(): void
    {
        $form = $this->form();
        [$email, $message] = [$this->id('email'), $this->id('message')]; // now 365 and 30 days

        // Told longer than the form now says: the form's shorter time applies
        $longer = $this->store(['message' => 400], [$email => 'ada@example.test', $message => 'Hello'], 'ada@example.test');
        // Told shorter than the form now says: never kept longer than told
        $shorter = $this->store(['message' => 10, 'email' => 20], [$email => 'bob@example.test', $message => 'Hi'], 'bob@example.test');
        // A field the form no longer has keeps its version's time
        $removed = $this->store([], [$email => 'cy@example.test', 'b9d0b1a2-0000-5000-8000-000000000001' => '+389 70 000 000'], 'cy@example.test', extra: ['id' => 'b9d0b1a2-0000-5000-8000-000000000001', 'name' => 'phone', 'type' => 'string', 'label' => 'Phone', 'privacy' => ['category' => 'contact', 'purpose' => 'To call', 'retention_days' => 5]]);
        unset($form);

        $this->prune('+6 days');
        self::assertSame([$email => 'cy@example.test'], $this->values($removed), 'The removed field\'s 5 days are over.');
        self::assertCount(2, $this->values($shorter));

        $this->prune('+5 days'); // 11 days
        self::assertSame([$email => 'bob@example.test'], $this->values($shorter), 'Told 10 days, though the form now says 30.');
        self::assertCount(2, $this->values($longer));

        $this->prune('+10 days'); // 21 days
        self::assertNull($this->service(Submissions::class)->find($shorter), 'Told 20 days for the address: nothing is left, so the submission goes.');

        $this->prune('+10 days'); // 31 days
        self::assertSame([$email => 'ada@example.test'], $this->values($longer), 'Told 400 days, but the form now says 30.');
        $submission = $this->service(Submissions::class)->find($longer);
        self::assertSame('ada@example.test', $submission['subject_email'] ?? null);
    }

    public function testTheSubjectsAddressGoesWithItsField(): void
    {
        $email = $this->id('email');
        $id = $this->store(['email' => 3], [$email => 'ada@example.test', $this->id('name') => 'Ada'], 'ada@example.test');

        $this->prune('+4 days');

        $submission = $this->service(Submissions::class)->find($id);
        self::assertNotNull($submission);
        self::assertNull($submission['subject_email']);
        self::assertSame([$this->id('name') => 'Ada'], $submission['values']);
    }

    public function testAnEmptySubmissionIsKeptNoLongerThanItsShortestField(): void
    {
        $id = $this->store([], [], null);

        $this->prune('+29 days');
        self::assertNotNull($this->service(Submissions::class)->find($id));
        $this->prune('+2 days');
        self::assertNull($this->service(Submissions::class)->find($id), 'Its shortest field, the message, is kept 30 days.');
    }

    public function testAPurgedFieldsValuesGoFromTheSubmissionsOfItsFormOnly(): void
    {
        $participant = $this->service(FormSubmissionsParticipant::class);
        $phone = 'b9d0b1a2-0000-5000-8000-000000000002';
        $field = ['id' => $phone, 'name' => 'phone', 'type' => 'string', 'label' => 'Phone', 'subject' => false, 'privacy' => ['category' => 'contact', 'purpose' => 'To call', 'retention_days' => 30]];
        $mine = [];
        for ($i = 0; $i < 3; ++$i) {
            $mine[] = $this->store([], [$phone => '070 00'.$i, $this->id('name') => 'Ada'], null, extra: $field, document: '0199a0f0-0000-7000-8000-0000000000f0');
        }
        $other = $this->store([], [$phone => '071 000'], null, extra: $field, name: 'other', document: '0199a0f0-0000-7000-8000-0000000000f1');

        self::assertSame(0, $participant->count('form', 'contact', ['phone']), 'No value is ever under a name.');
        self::assertSame(0, $participant->rename('form', 'contact', ['phone'], 'mobile', 10), 'A rename moves nothing: values are by field ID.');
        self::assertSame(0, $participant->purge('content-type', 'contact', ['phone'], 10));

        self::assertSame(2, $participant->purge('form', 'contact', ['phone'], 2));
        self::assertSame(1, $participant->purge('form', 'contact', ['phone'], 2));
        self::assertSame(0, $participant->purge('form', 'contact', ['phone'], 2), 'Done: called again, nothing changes.');

        foreach ($mine as $id) {
            self::assertSame([$this->id('name') => 'Ada'], $this->values($id));
        }

        // The subject's field purged: the address it was found by goes too
        $email = $this->id('email');
        $subject = $this->store([], [$email => 'ada@example.test', $this->id('name') => 'Ada'], 'ada@example.test', document: '0199a0f0-0000-7000-8000-0000000000f0');
        self::assertSame(1, $participant->purge('form', 'contact', ['email'], 10));
        $submission = $this->service(Submissions::class)->find($subject);
        self::assertNotNull($submission);
        self::assertNull($submission['subject_email']);
        self::assertSame([$this->id('name') => 'Ada'], $submission['values']);
        self::assertSame([$phone => '071 000'], $this->values($other), 'Another form\'s field of the same name.');
    }

    private function prune(string $later): void
    {
        $this->clock->modify($later);
        $this->service(MessageBusInterface::class)->dispatch(new PruneSubmissions());
        $this->runJobs();
    }

    private function form(): FormDefinition
    {
        $form = $this->service(Forms::class)->get('contact');
        \assert($form instanceof FormDefinition);

        return $form;
    }

    private function id(string $name): string
    {
        foreach ($this->form()->fields as $field) {
            if ($name === $field->name()) {
                return $field->id;
            }
        }

        throw new \LogicException($name);
    }

    /**
     * A submission sent with the form as it is, but with other retention days, an extra field, or as
     * another form.
     *
     * @param array<string, int>   $days   By field name
     * @param array<string, mixed> $values
     * @param array<string, mixed> $extra  A field the form doesn't have now
     */
    private function store(array $days, array $values, ?string $subject, array $extra = [], string $name = 'contact', ?string $document = null): string
    {
        $declared = $this->form()->declared;
        \assert(\is_array($declared['fields']));
        $fields = [];

        foreach ($declared['fields'] as $field) {
            \assert(\is_array($field) && \is_array($field['privacy']) && \is_string($field['name']));
            if (isset($days[$field['name']])) {
                $field['privacy']['retention_days'] = $days[$field['name']];
            }
            $fields[] = $field;
        }

        if ([] !== $extra) {
            $fields[] = $extra;
        }

        /** @var array<string, mixed> $version */
        $version = [...$declared, 'name' => $name, 'fields' => $fields, 'document' => $document, 'owner' => 'x'];

        return $this->service(Submissions::class)->store(Forms::definition($version), $values, $subject);
    }

    /**
     * @return array<string, mixed>
     */
    private function values(string $id): array
    {
        return $this->service(Submissions::class)->find($id)['values'] ?? [];
    }
}
