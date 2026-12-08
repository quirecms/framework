<?php

declare(strict_types=1);

namespace Quire\Newsletter\Tests;

use Quire\Mail\MailNotConfiguredException;
use Quire\Newsletter\Internal\Deliveries;
use Quire\Newsletter\Internal\IssueMail;
use Quire\Newsletter\Internal\Issues;
use Quire\Newsletter\Internal\Job\SendIssue;
use Quire\Newsletter\Internal\Job\SendIssueHandler;
use Quire\Newsletter\Internal\NewsletterData;
use Quire\Newsletter\Job\PruneSubscribers;
use Quire\Newsletter\NewsletterSettings;
use Quire\PersonalData\EmailAddress;
use Quire\Runtime\SiteReport;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * An issue is sent once, through the bulk transport, to the addresses subscribed when it's sent, a batch
 * a minute; each mail with its own unsubscribe link. A worker that dies is taken over; an address that
 * unsubscribes meanwhile is skipped. Nothing in it loads from elsewhere or tracks.
 */
final class IssueTest extends NewsletterTestCase
{
    #[\Override]
    protected function bulkTransport(): ?string
    {
        return 'testWithoutABulkTransportNoIssueIsSentAndTheSiteReportSaysSo' === $this->name() ? null : 'smtp://bulk.example.test:587';
    }

    public function testAnIssueGoesOnceToEverySubscriberWithItsOwnUnsubscribeLink(): void
    {
        foreach (['a@example.test', 'b@example.test', 'c@example.test'] as $email) {
            $this->subscribed($email);
        }

        $this->connection()->insert('quire.newsletter_subscriber', ['email' => 'pending@example.test', 'status' => 'pending', 'source' => 'footer', 'wording' => 'x', 'created_at' => '2026-12-01 10:00:00+00']);
        $this->connection()->insert('quire.newsletter_subscriber', ['email' => 'gone@example.test', 'status' => 'unsubscribed', 'source' => 'footer', 'wording' => 'x', 'created_at' => '2026-12-01 10:00:00+00', 'unsubscribed_at' => '2026-12-05 10:00:00+00']);
        $issues = $this->service(Issues::class);
        $id = $issues->create('December: three papers', "Hello.\n\nRead [the papers](/papers).", null);

        self::assertSame(3, $issues->audience());
        self::assertSame(3, $issues->send($id));
        $this->jobs();

        $mails = $this->mails();
        self::assertSame(['a@example.test', 'b@example.test', 'c@example.test'], array_map(static fn (\Symfony\Component\Mime\Email $mail): string => $mail->getTo()[0]->getAddress(), $mails));
        $links = array_map($this->unsubscribeLink(...), $mails);
        self::assertCount(3, array_unique($links), 'A link of its own each.');

        foreach ($mails as $mail) {
            self::assertSame('December: three papers', $mail->getSubject());
            self::assertSame('List-Unsubscribe=One-Click', $mail->getHeaders()->get('List-Unsubscribe-Post')?->getBodyAsString());
            self::assertStringContainsString(str_replace('/newsletter', '', $this->unsubscribeLink($mail)), (string) $mail->getHtmlBody(), 'And in the body.');
            self::assertStringContainsString('with '.$mail->getTo()[0]->getAddress().' on ', (string) $mail->getTextBody(), 'Why they get it.');
        }

        $issue = $issues->get($id);
        self::assertSame(['sent', 3], [$issue['status'] ?? null, $issue['recipients'] ?? null]);
        self::assertNotNull($issue['sent_at'] ?? null);
        self::assertEquals(3, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_unsubscribe'));
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_unsubscribe WHERE length(verifier_hash) <> 32'), 'Secrets only as hashes.');

        $this->expectExceptionMessageIsOrContains('This issue was sent already.');
        $issues->send($id);
    }

    public function testTheTextIsSanitizedLoadsNothingFromElsewhereAndItsLinksWorkInAMail(): void
    {
        $html = $this->service(IssueMail::class)->html("# Hi\n\n![pixel](https://tracker.example/p.gif)\n\n![ours](https://localhost/media/logo.png)\n\n![relative](/media/logo.png)\n\n<img src=\"/media/x.png\">\n\n<script>alert(1)</script>\n\n[About](/about) and [elsewhere](https://example.org/x).");

        // Not even the site's own: a mail client loading it tells the site who read what
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('logo.png', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertMatchesRegularExpression('~href="https://[^"/]+/about"~', $html);
        self::assertStringContainsString('href="https://example.org/x"', $html);
    }

    public function testAnAddressThatUnsubscribesMeanwhileIsSkipped(): void
    {
        $this->subscribed('a@example.test');
        $leaving = $this->subscribed('b@example.test');
        $issues = $this->service(Issues::class);
        $id = $issues->create('News', 'Text.', null);
        $issues->send($id);

        $this->connection()->update('quire.newsletter_subscriber', ['status' => 'unsubscribed', 'unsubscribed_at' => '2026-12-10 10:00:00+00'], ['id' => $leaving]);
        $this->jobs();

        self::assertSame(['a@example.test'], array_map(static fn (\Symfony\Component\Mime\Email $mail): string => $mail->getTo()[0]->getAddress(), $this->mails()));
        self::assertSame('sent', $issues->get($id)['status'] ?? null);
        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_delivery WHERE skipped_at IS NOT NULL'));
    }

    public function testItsSentABatchAMinuteAndADeadWorkersBatchIsTakenOver(): void
    {
        $this->setSetting(NewsletterSettings::PER_MINUTE, 2);

        foreach (range(1, 5) as $i) {
            $this->subscribed(\sprintf('s%d@example.test', $i));
        }

        $issues = $this->service(Issues::class);
        $id = $issues->create('News', 'Text.', null);
        $issues->send($id);
        $handler = $this->service(SendIssueHandler::class);

        $handler(new SendIssue($id));
        self::assertEquals(2, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_delivery WHERE sent_at IS NOT NULL'), 'One batch.');
        self::assertSame('sending', $issues->get($id)['status'] ?? null);

        // A worker took the next batch and died before sending it
        $this->service(Deliveries::class)->claim($id, 2);
        $handler(new SendIssue($id));
        self::assertEquals(3, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_delivery WHERE sent_at IS NOT NULL'), 'Not the taken ones, not yet.');

        $this->clock->modify(\sprintf('+%d minutes', Deliveries::CLAIM_MINUTES + 1));
        $handler(new SendIssue($id));
        self::assertEquals(5, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_delivery WHERE sent_at IS NOT NULL'), 'Taken over.');
        self::assertSame('sent', $this->service(Issues::class)->get($id)['status'] ?? null);
        self::assertEquals(5, $this->connection()->fetchOne('SELECT count(DISTINCT subscriber_id) FROM quire.newsletter_delivery WHERE sent_at IS NOT NULL'), 'Each once.');
    }

    public function testWithoutABulkTransportNoIssueIsSentAndTheSiteReportSaysSo(): void
    {
        $this->subscribed('a@example.test');
        $issues = $this->service(Issues::class);
        $id = $issues->create('News', 'Text.', null);

        try {
            $issues->send($id);
            self::fail('Refused.');
        } catch (MailNotConfiguredException) {
        }

        self::assertSame('draft', $issues->get($id)['status'] ?? null, 'Never through the main transport.');
        self::assertContains('The newsletter can\'t send issues: the site has no bulk email transport. Set MAILER_BULK_DSN (on Postmark, its broadcast stream).', $this->service(SiteReport::class)->report()['warnings']);
    }

    public function testASentIssueCantBeChanged(): void
    {
        $issues = $this->service(Issues::class);
        $id = $issues->create('News', 'Text.', null);
        $issues->update($id, 'News!', 'More text.');
        $issues->send($id);

        $this->expectExceptionMessageIsOrContains('Only a draft can be changed');
        $issues->update($id, 'Changed', 'Text.');
    }

    public function testASubjectIsOneLine(): void
    {
        $this->expectExceptionMessageIsOrContains('one line');
        $this->service(Issues::class)->create("News\r\nBcc: everyone@example.test", 'Text.', null);
    }

    public function testDeliveriesAreKeptWhileTheSubscriberIsSoTheirLinksKeepWorking(): void
    {
        $this->subscribed('a@example.test');
        $issues = $this->service(Issues::class);
        $issues->send($issues->create('News', 'Text.', null));
        $this->jobs();
        $link = $this->unsubscribeLink($this->mails()[0]);

        $this->clock->modify('+2 years');
        $this->service(MessageBusInterface::class)->dispatch(new PruneSubscribers());
        $this->runJobs();

        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_delivery'));
        $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Unsubscribe from the newsletter');
    }

    public function testTheIssuesSentToAnAddressAreInItsData(): void
    {
        $this->subscribed('a@example.test');
        $issues = $this->service(Issues::class);
        $issues->send($issues->create('December', 'Text.', null));
        $this->jobs();

        $groups = $this->service(NewsletterData::class)->export(EmailAddress::parse('A@example.test'), 1)->groups;
        self::assertSame(['Newsletter subscription', 'Newsletter issues sent'], array_map(static fn (\Quire\PersonalData\ExportGroup $group): string => $group->label, $groups));
        self::assertSame('December', $groups[1]->items[0]['Issue']);

        $this->service(NewsletterData::class)->erase(EmailAddress::parse('a@example.test'), 1);
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_delivery'));
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_unsubscribe'));
    }
}
