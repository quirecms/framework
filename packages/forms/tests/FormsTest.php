<?php

declare(strict_types=1);

namespace Quire\Forms\Tests;

use Psr\Cache\CacheItemPoolInterface;
use Quire\Forms\Internal\FormDefinition;
use Quire\Forms\Internal\Forms;
use Quire\Forms\Internal\Http\SubmitController;
use Quire\Forms\Internal\Submissions;
use Quire\Mail\Internal\Transports;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mime\Email;

/**
 * A visitor sends the site's contact form: it's taken only from the site's own page, with the token it was
 * rendered with, within the rate limit and with its values checked; then kept by field ID with the version
 * of the form, and mailed in the background.
 */
final class FormsTest extends ExtensionTestCase
{
    use ClockSensitiveTrait;

    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-fixture-pages', 'quire-forms', 'quire-fixture-forms'];

    private MockClock $clock;

    /** @var array{array<string>, int<0, 63>} */
    private array $proxies;

    private string $page;

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // -1 when nothing is trusted, which is none of the headers
        $headers = max(0, Request::getTrustedHeaderSet());
        \assert($headers <= 63);
        $this->proxies = [Request::getTrustedProxies(), $headers];
        $this->service(CacheItemPoolInterface::class)->clear();
        $clock = self::mockTime(new \DateTimeImmutable('2026-12-09 10:00:00+00:00'));
        \assert($clock instanceof MockClock);
        $this->clock = $clock;
        self::getContainer()->set(Transports::class, new Transports(['testASubmissionIsKeptWhenTheSiteSendsNoEmails' === $this->name() ? 'null://null' : 'smtp://smtp.example.test:587']));
        $this->page = '/'.ltrim($this->content('page', 'Contact us')->body("Write to us.\n\n[[form name=contact]]")->published()->create()->path, '/');
    }

    #[\Override]
    protected function tearDown(): void
    {
        Request::setTrustedProxies(...$this->proxies);
        parent::tearDown();
    }

    public function testThePageShowsTheFormAndSetsNoCookie(): void
    {
        $crawler = $this->client->request('GET', $this->page);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form#form-contact[action="/forms/contact"]'));
        self::assertSame(['fields[name]', 'fields[email]', 'fields[topic]', 'fields[seats]', 'fields[message]', 'fields[consent]'], $crawler->filter('form#form-contact [name^="fields"]')->each(static fn (Crawler $input): string => (string) $input->attr('name')));
        self::assertFalse($this->client->getResponse()->headers->has('Set-Cookie'), 'No session: the page stays cacheable, and asks no consent.');
    }

    public function testASubmissionIsKeptByFieldIdAndMailedToTheSite(): void
    {
        $this->send($this->filled());

        self::assertResponseRedirects($this->page.'?sent=contact#form-contact', 303);
        /** @var array{values: string, subject_email: string}|false $row */
        $row = $this->connection()->fetchAssociative('SELECT s."values", s.subject_email, v.definition FROM quire.forms_submission s JOIN quire.forms_version v ON v.id = s.version_id');
        self::assertIsArray($row);
        $values = json_decode($row['values'], true);
        self::assertIsArray($values);
        self::assertSame('ada@example.test', $row['subject_email'], 'Lowercased whole, for finding it again.');
        self::assertContains('Ada Lovelace', $values);
        self::assertContains(4, $values, 'A whole number, not text.');
        self::assertContains(true, $values);
        foreach (array_keys($values) as $key) {
            self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $key, 'Keyed by field ID: a renamed field\'s values stay put.');
        }

        $crawler = $this->client->request('GET', $this->page.'?sent=contact');
        self::assertSelectorTextContains('#form-contact[role="status"]', 'Thanks! We answer within two working days.');
        self::assertCount(0, $crawler->filter('form#form-contact'));

        $this->runJobs();
        $mails = self::getMailerMessages();
        self::assertCount(2, $mails);
        [$owner, $acknowledgement] = $mails;
        \assert($owner instanceof Email && $acknowledgement instanceof Email);
        self::assertSame('office@example.test', $owner->getTo()[0]->getAddress());
        self::assertSame('ada@example.test', $owner->getReplyTo()[0]->getAddress(), 'Answered by replying.');
        self::assertStringContainsString('The draw is next week', (string) $owner->getTextBody());

        self::assertSame('ada@example.test', $acknowledgement->getTo()[0]->getAddress());
        self::assertSame([], $acknowledgement->getReplyTo());
        foreach (['Ada Lovelace', 'The draw is next week', 'Sales'] as $typed) {
            self::assertStringNotContainsString($typed, $acknowledgement->getTextBody().$acknowledgement->getHtmlBody().$acknowledgement->getSubject(), 'Nothing the visitor wrote goes to an address nobody checked.');
        }
        self::assertStringContainsString('Thanks! We answer within two working days.', (string) $acknowledgement->getTextBody());
    }

    public function testAnAddressGetsOneAcknowledgementADay(): void
    {
        // The new ones since the last look: the mail log keeps the test's earlier requests' emails too
        $seen = 0;
        $acknowledgements = function () use (&$seen): int {
            $this->runJobs();
            $all = \count(array_filter(self::getMailerMessages(), static fn (object $mail): bool => $mail instanceof Email && 'ada@example.test' === ($mail->getTo()[0] ?? null)?->getAddress()));
            $new = $all - $seen;
            $seen = $all;

            return $new;
        };

        $this->send($this->filled());
        self::assertSame(1, $acknowledgements());

        $this->send([...$this->filled(), 'email' => 'ADA@example.TEST']);
        self::assertSame(0, $acknowledgements(), 'Sent again, it isn\'t acknowledged again: nobody can aim the site\'s mail at someone.');
        self::assertEquals(2, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_submission'), 'Kept and mailed to the site all the same.');

        $this->clock->modify('+1 day');
        $this->send($this->filled());
        self::assertSame(1, $acknowledgements());
    }

    public function testSubmissionsOfTheSameFormShareItsVersion(): void
    {
        $this->send($this->filled());
        $this->send($this->filled());

        self::assertEquals(2, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_submission'));
        /** @var array{id: string, form: string, document_id: ?string, schema_revision_id: ?string, definition: string}|false $version */
        $version = $this->connection()->fetchAssociative('SELECT id, form, document_id, schema_revision_id, definition FROM quire.forms_version');
        self::assertIsArray($version);
        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_version'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $version['id']);
        self::assertSame(['contact', null, null], [$version['form'], $version['document_id'], $version['schema_revision_id']], 'Declared in code, not made in the admin.');
        /** @var array{fields: list<array{privacy: array{retention_days: int}}>} $definition */
        $definition = json_decode($version['definition'], true);
        self::assertSame([365, 365, 730, 730, 30, 365], array_map(static fn (array $field): int => $field['privacy']['retention_days'], $definition['fields']), 'What each field\'s values are kept for, as the visitor was told.');

        $form = $this->service(Forms::class)->get('contact');
        \assert($form instanceof FormDefinition);
        /** @var array<string, mixed> $declared */
        $declared = [...$form->declared, 'confirmation' => 'Changed', 'owner' => 'x'];
        $this->service(Submissions::class)->store(Forms::definition($declared), [], null);
        self::assertEquals(2, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_version'), 'Named by what it says: a changed form is a new version.');
    }

    public function testASubmissionIsKeptWhenTheSiteSendsNoEmails(): void
    {
        $this->send($this->filled());

        $this->runJobs(); // a failed job throws here
        self::assertCount(0, self::getMailerMessages());
        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_submission'));
    }

    public function testOnlyTheSitesOwnPagesMaySendIt(): void
    {
        foreach ([[], ['HTTP_SEC_FETCH_SITE' => 'cross-site'], ['HTTP_SEC_FETCH_SITE' => 'same-site'], ['HTTP_ORIGIN' => 'https://evil.test']] as $headers) {
            $this->send($this->filled(), $headers);
            self::assertResponseStatusCodeSame(403, json_encode($headers, \JSON_THROW_ON_ERROR));
        }

        $this->send($this->filled(), ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects();
        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_submission'));
    }

    public function testAScriptsSubmissionIsToldItWorkedAndNothingIsKept(): void
    {
        $this->send($this->filled(), extra: ['website' => 'https://spam.test']);

        self::assertResponseRedirects($this->page.'?sent=contact#form-contact', 303);
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_submission'));
        $this->runJobs();
        self::assertCount(0, self::getMailerMessages());
    }

    public function testATokenIsTakenOnceForItsFormAfterAPersonCouldHaveFilledItIn(): void
    {
        $token = $this->token();

        $this->send($this->filled(), token: $token, wait: 1);
        self::assertResponseStatusCodeSame(422, 'Too soon: a script.');

        $this->send($this->filled(), token: $token);
        self::assertResponseRedirects();
        $this->send($this->filled(), token: $token);
        self::assertResponseStatusCodeSame(422, 'Twice.');

        $valid = $this->token();
        $this->send($this->filled(), token: substr($valid, 0, -1).(str_ends_with($valid, '0') ? '1' : '0'));
        self::assertResponseStatusCodeSame(422, 'Changed.');

        $old = $this->token();
        $this->clock->modify('+25 hours');
        $this->send($this->filled(), token: $old);
        self::assertResponseStatusCodeSame(422, 'Too late.');
        self::assertSelectorTextContains('.quire-form__summary', 'open too long');
        self::assertSame('Ada Lovelace', $this->client->getCrawler()->filter('input[name="fields[name]"]')->attr('value'), 'What was typed is kept.');

        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_submission'));
    }

    public function testWhatsWrongIsSaidByFieldAndWhatWasTypedKept(): void
    {
        $crawler = $this->send(['name' => '', 'email' => 'not-an-address', 'topic' => 'Spam', 'seats' => '99', 'message' => str_repeat('x', 2001)]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $errors = $crawler->filter('.quire-form__error')->each(static fn (Crawler $error): string => $error->text());
        self::assertSame(['Fill in this field.', 'Enter an email address, e.g. name@example.com.', 'Choose from the options.', 'Enter a number from 1 to 20.', 'Use at most 2000 characters (now 2001).', 'Tick this box to send the form.'], $errors);
        self::assertSame('not-an-address', $crawler->filter('input[name="fields[email]"]')->attr('value'));
        self::assertSame($this->page, $crawler->filter('input[name="back"]')->attr('value'), 'Sent again from here, it still goes back to the page.');
        self::assertSame('true', $crawler->filter('input[name="fields[email]"]')->attr('aria-invalid'));
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_submission'));
    }

    public function testTheRateLimitIsPerFormAndRealAddressBehindTheProxy(): void
    {
        Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_FOR);

        for ($i = 0; $i < SubmitController::LIMIT; ++$i) {
            $this->send($this->filled(), ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7']);
            self::assertResponseRedirects();
        }

        $this->send($this->filled(), ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7']);
        self::assertResponseStatusCodeSame(429);

        $this->send($this->filled(), ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_X_FORWARDED_FOR' => '198.51.100.4']);
        self::assertResponseRedirects(message: 'Another visitor behind the same proxy has a budget of their own.');
    }

    public function testAnUnknownFormIsNotFoundAndItsShortcodeShowsNothing(): void
    {
        $this->client->request('POST', '/forms/nope', [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseStatusCodeSame(404);

        $path = '/'.ltrim($this->content('page', 'Other')->body("Before.\n\n[[form name=nope]]\n\n[[form name=\"../x\"]]")->published()->create()->path, '/');
        $crawler = $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('form.quire-form'));
    }

    /**
     * @return array<string, string>
     */
    private function filled(): array
    {
        return ['name' => 'Ada Lovelace', 'email' => 'Ada@EXAMPLE.test', 'topic' => 'Sales', 'seats' => '4', 'message' => "The draw is next week.\r\nCan we talk?", 'consent' => '1'];
    }

    private function token(): string
    {
        $crawler = $this->client->request('GET', $this->page);

        return (string) $crawler->filter('form#form-contact input[name="token"]')->attr('value');
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $headers
     * @param array<string, string> $extra   Sent beside the fields
     */
    private function send(array $fields, array $headers = ['HTTP_SEC_FETCH_SITE' => 'same-origin'], ?string $token = null, int $wait = 5, array $extra = []): Crawler
    {
        $token ??= $this->token();
        $this->clock->modify(\sprintf('+%d seconds', $wait));

        return $this->client->request('POST', '/forms/contact', ['token' => $token, 'back' => $this->page, 'website' => '', ...$extra, 'fields' => $fields], [], $headers);
    }
}
