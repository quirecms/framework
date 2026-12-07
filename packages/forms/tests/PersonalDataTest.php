<?php

declare(strict_types=1);

namespace Quire\Forms\Tests;

use Doctrine\DBAL\Connection;
use Quire\Forms\Internal\FormDefinition;
use Quire\Forms\Internal\Forms;
use Quire\Forms\Internal\FormsData;
use Quire\Forms\Internal\Submissions;
use Quire\PersonalData\EmailAddress;
use Quire\PersonalData\Internal\PersonalDataRegistry;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * A person's form submissions are found by the address in each form's subject field, whatever its case:
 * exported under the labels they were sent with, and erased whole.
 */
final class PersonalDataTest extends ExtensionTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-fixture-pages', 'quire-forms', 'quire-fixture-forms'];

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testSubmissionsAreExportedAndErasedByTheirSubjectsAddress(): void
    {
        self::assertArrayHasKey(FormsData::ID, $this->service(PersonalDataRegistry::class)->exporters());
        self::assertArrayHasKey(FormsData::ID, $this->service(PersonalDataRegistry::class)->erasers());

        $this->store('ada@example.test', 'First');
        // Stored before addresses were lowercased, or by another way in: still hers
        $this->store('Ada@Example.TEST', 'Second');
        $bobs = $this->store('bob@example.test', 'Not hers');
        $nobodys = $this->service(Submissions::class)->store($this->form(), [$this->id('message') => 'No address'], null);

        $kernel = self::$kernel;
        self::assertInstanceOf(KernelInterface::class, $kernel);
        $export = new CommandTester(new Application($kernel)->find('quire:personal-data:export'));
        self::assertSame(0, $export->execute(['email' => 'ADA@example.test']));
        $json = json_decode($export->getDisplay(), true);
        self::assertIsArray($json);
        $display = json_encode($json[FormsData::ID] ?? null, \JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"Message":"First"', $display, 'Under the label it was sent with.');
        self::assertStringContainsString('"Message":"Second"', $display);
        self::assertStringNotContainsString('Not hers', $display);
        self::assertStringNotContainsString('No address', $display);

        $erased = $this->service(FormsData::class)->erase(EmailAddress::parse('ada@EXAMPLE.test'), 1);
        self::assertSame(2, $erased->removed);
        self::assertTrue($erased->done);
        self::assertSame(2, $this->service(Connection::class)->fetchOne('SELECT count(*) FROM quire.forms_submission WHERE id IN (?, ?)', [$bobs, $nobodys]), 'Another\'s, and one without an address, stay.');
        self::assertSame([], $this->service(FormsData::class)->export(EmailAddress::parse('ada@example.test'), 1)->groups);
    }

    public function testManySubmissionsAreExportedAndErasedPageByPage(): void
    {
        $first = $this->store('ada@example.test', 'One');
        $this->service(Connection::class)->executeStatement(
            'INSERT INTO quire.forms_submission (id, form, version_id, "values", subject_email, created_at) SELECT uuidv7(), form, version_id, "values", subject_email, created_at + make_interval(secs => n) FROM quire.forms_submission, generate_series(1, 100) AS n WHERE id = ?',
            [$first],
        );
        $data = $this->service(FormsData::class);
        $email = EmailAddress::parse('ada@example.test');

        $page = $data->export($email, 1);
        self::assertFalse($page->done);
        self::assertCount(100, $page->groups[0]->items ?? []);
        $page = $data->export($email, 2);
        self::assertTrue($page->done);
        self::assertCount(1, $page->groups[0]->items ?? []);

        $erased = $data->erase($email, 1);
        self::assertSame([100, false], [$erased->removed, $erased->done]);
        $erased = $data->erase($email, 2);
        self::assertSame([1, true], [$erased->removed, $erased->done]);
    }

    public function testFindingSubmissionsByAddressUsesItsIndex(): void
    {
        $connection = $this->service(Connection::class);
        $connection->executeStatement('SET LOCAL enable_seqscan = off');
        $plan = implode("\n", array_filter($connection->fetchFirstColumn("EXPLAIN SELECT id FROM quire.forms_submission WHERE lower(subject_email) = lower('ada@example.test')"), \is_string(...)));

        self::assertStringContainsString('forms_submission_subject_idx', $plan);
    }

    private function store(string $subject, string $message): string
    {
        return $this->service(Submissions::class)->store($this->form(), [$this->id('email') => $subject, $this->id('message') => $message], $subject);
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
}
