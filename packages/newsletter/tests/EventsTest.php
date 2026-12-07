<?php

declare(strict_types=1);

namespace Quire\Newsletter\Tests;

use Quire\Newsletter\Internal\Http\EventsController;
use Quire\Newsletter\Internal\Issues;
use Quire\Newsletter\Internal\NewsletterData;
use Quire\Newsletter\Internal\Suppression;
use Quire\Newsletter\Internal\Tokens;
use Quire\Newsletter\Internal\Webhook;
use Quire\PersonalData\AddressFingerprints;
use Quire\PersonalData\EmailAddress;
use Quire\Runtime\SiteReport;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Postmark's webhook: only with its credentials; a hard bounce or a spam complaint means the address is
 * never mailed again, even if it's typed in again; the recipient's unsubscribe at Postmark unsubscribes.
 * Every accepted event gets the same answer.
 */
final class EventsTest extends NewsletterTestCase
{
    private string $username;

    private string $secret;

    #[\Override]
    protected function bulkTransport(): string
    {
        return 'smtp://bulk.example.test:587';
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        [$this->username, $this->secret] = $this->service(Webhook::class)->rotate(Webhook::POSTMARK);
    }

    public function testOnlyTheWebhooksCredentialsAreTaken(): void
    {
        $this->subscribed('ada@example.test');
        $complaint = ['RecordType' => 'SpamComplaint', 'Email' => 'ada@example.test'];

        $this->event($complaint, null, null);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('Basic realm="newsletter"', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        $this->event($complaint, $this->username, 'wrong');
        self::assertResponseStatusCodeSame(401);
        $this->event($complaint, 'someone', $this->secret);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('subscribed', $this->statusOf('ada@example.test'));

        // New credentials end the old ones
        [$username, $secret] = $this->service(Webhook::class)->rotate(Webhook::POSTMARK);
        $this->event($complaint, $this->username, $this->secret);
        self::assertResponseStatusCodeSame(401);
        $this->event($complaint, $username, $secret);
        self::assertResponseIsSuccessful();
    }

    public function testAHardBounceOrAComplaintMeansNeverAgain(): void
    {
        $this->subscribed('bounced@example.test');
        $this->subscribed('angry@example.test');

        $this->event(['RecordType' => 'Bounce', 'Type' => 'HardBounce', 'Email' => 'Bounced@example.test']);
        self::assertResponseIsSuccessful();
        $this->event(['RecordType' => 'SpamComplaint', 'Email' => 'angry@example.test']);

        self::assertNull($this->statusOf('bounced@example.test'), 'Deleted.');
        self::assertNull($this->statusOf('angry@example.test'));
        self::assertSame(['bounce', 'complaint'], $this->connection()->fetchFirstColumn('SELECT reason FROM quire.newsletter_suppression ORDER BY reason'));
        self::assertEquals(0, $this->connection()->fetchOne("SELECT count(*) FROM quire.newsletter_suppression WHERE position(convert_to('angry', 'UTF8') in hash) > 0"));

        // Typed in again: the same answer as anyone's, and nothing kept or sent
        $this->signUp('ANGRY@example.test');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Check your inbox');
        $this->jobs();
        self::assertNull($this->statusOf('angry@example.test'));
        self::assertSame([], $this->mails());

        // A person's request to forget them doesn't undo a complaint
        $this->service(NewsletterData::class)->erase(EmailAddress::parse('angry@example.test'), 1);
        self::assertEquals(2, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_suppression'));
    }

    public function testASuppressionOutlivesTheAppSecret(): void
    {
        $this->event(['RecordType' => 'SpamComplaint', 'Email' => 'angry@example.test']);

        // Keyed with the site's own key, kept in the database, not the app secret, which is rotated after
        // an incident: a fingerprint is what AddressFingerprints makes, whatever the app secret is
        $this->signUp('angry@example.test');
        $this->jobs();

        self::assertNull($this->statusOf('angry@example.test'));
        self::assertSame([], $this->mails());
        self::assertSame($this->service(AddressFingerprints::class)->of(EmailAddress::parse('angry@example.test'), Suppression::PURPOSE), Tokens::bytes($this->connection()->fetchOne('SELECT hash FROM quire.newsletter_suppression')), 'Keyed with the site\'s own key.');
        self::assertNotSame($this->service(AddressFingerprints::class)->of(EmailAddress::parse('angry@example.test'), 'quire-newsletter.other'), $this->service(AddressFingerprints::class)->of(EmailAddress::parse('angry@example.test'), Suppression::PURPOSE), 'A fingerprint per purpose.');
    }

    public function testAnEventForSomethingThatIsntAnAddressChangesNothing(): void
    {
        $this->event(['RecordType' => 'SpamComplaint', 'Email' => 'not an address']);

        self::assertResponseIsSuccessful();
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_suppression'));
    }

    public function testASoftBounceOrAnythingElseChangesNothing(): void
    {
        $this->subscribed('ada@example.test');

        foreach ([
            ['RecordType' => 'Bounce', 'Type' => 'SoftBounce', 'Email' => 'ada@example.test'],
            ['RecordType' => 'Bounce', 'Type' => 'Transient', 'Email' => 'ada@example.test'],
            ['RecordType' => 'Delivery', 'Recipient' => 'ada@example.test'],
            ['RecordType' => 'SubscriptionChange', 'Recipient' => 'ada@example.test', 'SuppressSending' => false],
            ['Email' => ['ada@example.test']],
            [],
        ] as $event) {
            $this->event($event);
            self::assertResponseIsSuccessful();
        }

        self::assertSame('subscribed', $this->statusOf('ada@example.test'));
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_suppression'));
    }

    public function testAnUnsubscribeAtThePostmarkUnsubscribes(): void
    {
        $this->subscribed('ada@example.test');
        $this->event(['RecordType' => 'SubscriptionChange', 'Recipient' => 'ada@example.test', 'SuppressSending' => true, 'SuppressionReason' => 'ManualSuppression']);

        self::assertResponseIsSuccessful();
        self::assertSame('unsubscribed', $this->statusOf('ada@example.test'));
    }

    public function testAnUnknownAddressGetsTheSameAnswer(): void
    {
        $this->subscribed('ada@example.test');
        $this->event(['RecordType' => 'SpamComplaint', 'Email' => 'ada@example.test']);
        $known = [$this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent()];
        $this->event(['RecordType' => 'SpamComplaint', 'Email' => 'nobody@example.test']);

        self::assertSame($known, [$this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent()]);
    }

    public function testABodyTooLargeOrNotJsonIsRefused(): void
    {
        $this->client->request('POST', '/newsletter/events/postmark', [], [], $this->auth(), str_repeat('x', EventsController::MAX_BYTES + 1));
        self::assertResponseStatusCodeSame(413);
        $this->client->request('POST', '/newsletter/events/postmark', [], [], $this->auth(), '{"RecordType":');
        self::assertResponseStatusCodeSame(400);
    }

    public function testTheSiteReportSaysWhenTheWebhookIsMissingOrQuietWhileIssuesGoOut(): void
    {
        $warnings = fn (): array => array_values(array_filter($this->service(SiteReport::class)->report()['warnings'], static fn (string $warning): bool => str_contains($warning, 'webhook')));
        $this->connection()->executeStatement('DELETE FROM quire.newsletter_webhook');
        self::assertSame([], $warnings(), 'No issues, no warning.');

        $this->subscribed('ada@example.test');
        $issues = $this->service(Issues::class);
        $issues->send($issues->create('News', 'Text.', null));
        self::assertSame(['The newsletter hears of no bounces or spam complaints: its webhook isn\'t set up. Run "quire:newsletter:webhook".'], $warnings());

        [$this->username, $this->secret] = $this->service(Webhook::class)->rotate(Webhook::POSTMARK);
        self::assertSame([], $warnings());
        $this->clock->modify('+20 days');
        $issues->send($issues->create('More news', 'Text.', null));
        $this->clock->modify('+15 days');
        self::assertSame(['The newsletter heard nothing from its webhook in 30 days while it sent issues. Check the webhook in Postmark.'], $warnings());

        $this->event(['RecordType' => 'Delivery', 'Recipient' => 'ada@example.test']);
        self::assertSame([], $warnings());
    }

    public function testTheCommandShowsNewCredentialsOnce(): void
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester(new Application(self::$kernel)->find('quire:newsletter:webhook'));
        $tester->setInputs(['yes']);
        $tester->execute([]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(1, preg_match('/Username: (\S+)\s+Password: (\S+)/', $tester->getDisplay(), $shown));
        self::assertStringContainsString('https://localhost/newsletter/events/postmark', $tester->getDisplay());
        self::assertTrue($this->service(Webhook::class)->accepts(Webhook::POSTMARK, $shown[1], $shown[2]));
        self::assertFalse($this->service(Webhook::class)->accepts(Webhook::POSTMARK, $this->username, $this->secret), 'The old ones stop.');
        self::assertEquals(0, $this->connection()->fetchOne("SELECT count(*) FROM quire.newsletter_webhook WHERE position(convert_to(?, 'UTF8') in secret_hash) > 0", [$shown[2]]), 'Kept only as a hash.');
    }

    /**
     * @param array<mixed> $event
     */
    private function event(array $event, ?string $username = '', ?string $secret = ''): void
    {
        $server = ['CONTENT_TYPE' => 'application/json', ...('' === $username ? $this->auth() : (null === $username ? [] : ['PHP_AUTH_USER' => $username, 'PHP_AUTH_PW' => (string) $secret]))];
        $this->client->request('POST', '/newsletter/events/postmark', [], [], $server, json_encode($event, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, string>
     */
    private function auth(): array
    {
        return ['PHP_AUTH_USER' => $this->username, 'PHP_AUTH_PW' => $this->secret];
    }
}
