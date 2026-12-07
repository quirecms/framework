<?php

declare(strict_types=1);

namespace Quire\Forms\Tests;

use Psr\Cache\CacheItemPoolInterface;
use Quire\Content\Content;
use Quire\Fixtures\Forms\RecordingOptIn;
use Quire\Forms\Internal\FormRenderer;
use Quire\Mail\Internal\Transports;
use Quire\Media\FileField;
use Quire\Runtime\SiteReport;
use Quire\Storage\ObjectStore;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * A form's opt-in box hands the visitor's address to another extension's action when ticked: never ticked
 * to start with, run in the background after the submission is kept, and never at the cost of the
 * submission or the form's own mail.
 */
final class OptInTest extends ExtensionTestCase
{
    use ClockSensitiveTrait;

    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-media', 'quire-fixture-pages', 'quire-fixture-media', 'quire-forms', 'quire-fixture-forms'];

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
        $this->service(CacheItemPoolInterface::class)->clear();
        $clock = self::mockTime(new \DateTimeImmutable('2026-12-10 10:00:00+00:00'));
        \assert($clock instanceof MockClock);
        $this->clock = $clock;
        self::getContainer()->set(Transports::class, new Transports(['smtp://smtp.example.test:587']));
        RecordingOptIn::$optIns = [];
    }

    public function testTheBoxIsUntickedAndOptional(): void
    {
        $form = new Crawler($this->service(FormRenderer::class)->render('question'));
        $box = $form->filter('input[type="checkbox"][name="fields[newsletter]"]');

        self::assertCount(1, $box);
        self::assertNull($box->attr('checked'));
        self::assertNull($box->attr('required'));
    }

    public function testATickedBoxIsHandedToItsActionAfterTheSubmissionIsKept(): void
    {
        $this->ask('Ada@EXAMPLE.test', ticked: true);
        self::assertSame([], $this->recorded(), 'Not in the visitor\'s request.');

        $this->runJobs();

        self::assertCount(1, $this->recorded());
        $optIn = $this->recorded()[0] ?? null;
        \assert($optIn instanceof \Quire\Forms\OptIn);
        self::assertSame(['ada@example.test', 'question', 'newsletter', false], [$optIn->email, $optIn->form, $optIn->field, $optIn->mailedByForm]);
        self::assertSame($this->connection()->fetchOne('SELECT version_id FROM quire.forms_submission'), $optIn->versionId, 'The wording the visitor saw.');
        self::assertSame($this->connection()->fetchOne('SELECT id FROM quire.forms_submission'), $optIn->submissionId);

        $this->ask('bob@example.test', ticked: false);
        $this->runJobs();
        self::assertCount(1, $this->recorded(), 'Unticked, nothing.');
    }

    public function testAFailingActionCostsNeitherTheSubmissionNorItsMail(): void
    {
        $this->ask('fail@example.test', ticked: true);
        $this->runJobs();

        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_submission'));
        self::assertCount(1, array_filter($this->mails(), static fn (RawMessage $mail): bool => $mail instanceof Email && 'office@example.test' === $mail->getTo()[0]->getAddress()), 'The site still gets it.');
    }

    public function testAFormThatMailsTheVisitorCarriesTheActionsBlockInThatMail(): void
    {
        $report = $this->publication();
        $this->requestPdf($report, 'ada@example.test', ticked: true);
        $this->runJobs();

        $mails = $this->mails();
        self::assertCount(1, $mails, 'One mail: the action sends none of its own.');
        $mail = $mails[0];
        \assert($mail instanceof Email);
        self::assertStringContainsString('Confirm the newsletter', (string) $mail->getTextBody());
        self::assertStringContainsString('<p class="opt-in">Confirm the newsletter</p>', (string) $mail->getHtmlBody());
        self::assertTrue($this->recorded()[0]->mailedByForm);
    }

    public function testTheDownloadGoesOutWhenTheActionFails(): void
    {
        $this->requestPdf($this->publication(), 'fail@example.test', ticked: true);
        $this->runJobs();

        $mails = $this->mails();
        self::assertCount(1, $mails);
        \assert($mails[0] instanceof Email);
        self::assertStringContainsString('/forms/download/', (string) $mails[0]->getTextBody());
        self::assertStringNotContainsString('Confirm the newsletter', (string) $mails[0]->getTextBody());
    }

    public function testAnOptInNoEnabledExtensionProvidesIsntOffered(): void
    {
        $form = new Crawler($this->service(FormRenderer::class)->render('pdf', $this->publication()->id));

        self::assertCount(1, $form->filter('[name="fields[newsletter]"]'));
        self::assertCount(0, $form->filter('[name="fields[updates]"]'));
        self::assertContains('The form "pdf" doesn\'t offer its opt-in "updates": no enabled extension provides "quire-missing.updates". Enable the extension that does, or remove the opt-in.', $this->service(SiteReport::class)->report()['warnings']);
    }

    private function ask(string $email, bool $ticked): void
    {
        $token = (string) new Crawler($this->service(FormRenderer::class)->render('question'))->filter('input[name="token"]')->attr('value');
        $this->clock->modify('+5 seconds');
        $fields = ['email' => $email, 'question' => 'How?', ...$ticked ? ['newsletter' => '1'] : []];
        $this->client->request('POST', '/forms/question', ['token' => $token, 'back' => '/', 'website' => '', 'fields' => $fields], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseRedirects();
    }

    private function requestPdf(Content $item, string $email, bool $ticked): void
    {
        $token = (string) new Crawler($this->service(FormRenderer::class)->render('pdf', $item->id))->filter('input[name="token"]')->attr('value');
        $this->clock->modify('+5 seconds');
        $fields = ['email' => $email, ...$ticked ? ['newsletter' => '1'] : []];
        $this->client->request('POST', '/forms/pdf', ['token' => $token, 'back' => '/', 'website' => '', 'target' => $item->id, 'fields' => $fields], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseIsSuccessful();
    }

    private function publication(): Content
    {
        $object = $this->service(ObjectStore::class)->store(FileField::PRIVATE_DISK, "%PDF-1.4\n%%EOF\n");

        return $this->content('publication', 'Annual report')
            ->fields(['pdf' => ['id' => $object->id, 'name' => 'report.pdf', 'type' => 'application/pdf', 'size' => $object->size], 'gated' => true])
            ->published(new \DateTimeImmutable('2020-01-01'))
            ->create();
    }

    /**
     * @phpstan-impure
     *
     * @return list<RawMessage>
     */
    private function mails(): array
    {
        return array_values(self::getMailerMessages());
    }

    /**
     * @phpstan-impure
     *
     * @return list<\Quire\Forms\OptIn>
     */
    private function recorded(): array
    {
        return RecordingOptIn::$optIns;
    }
}
