<?php

declare(strict_types=1);

namespace Quire\Newsletter\Tests;

use Quire\Content\Content;
use Quire\Forms\Internal\FormRenderer;
use Quire\Media\FileField;
use Quire\Storage\ObjectStore;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A form's "Also send me the newsletter" box makes the address pending, never subscribed: a form that
 * mails the visitor (a download) carries the confirm button in that mail, any other gets a confirm mail of
 * its own. Nothing the newsletter does costs the form its submission or its mail.
 */
final class OptInTest extends NewsletterTestCase
{
    public function testADownloadMailCarriesTheConfirmButtonAndNobodyIsSubscribedUntilItsPressed(): void
    {
        $this->requestReport('Ada@example.test', ticked: true);
        $this->jobs();

        $mails = $this->mails();
        self::assertCount(1, $mails, 'One mail: the download, with the button.');
        self::assertStringContainsString('/forms/download/', (string) $mails[0]->getTextBody());
        self::assertStringContainsString('You also asked for the newsletter', (string) $mails[0]->getHtmlBody());
        self::assertSame(['pending', 'form:report'], array_values((array) $this->connection()->fetchAssociative('SELECT status, source FROM quire.newsletter_subscriber WHERE email = ?', ['ada@example.test'])));
        self::assertSame($this->connection()->fetchOne('SELECT version_id FROM quire.forms_submission'), $this->connection()->fetchOne('SELECT wording FROM quire.newsletter_subscriber'), 'The form\'s wording the visitor saw.');

        $this->client->request('POST', $this->confirmLink($mails[0]), [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertSame('subscribed', $this->statusOf('ada@example.test'));
    }

    public function testAnUntickedBoxAddsNobody(): void
    {
        $this->requestReport('ada@example.test', ticked: false);
        $this->jobs();

        self::assertCount(1, $this->mails());
        self::assertStringNotContainsString('newsletter', (string) $this->mails()[0]->getTextBody());
        self::assertNull($this->statusOf('ada@example.test'), 'A download alone never adds an address.');
    }

    public function testASubscribedAddressGetsTheDownloadWithoutTheButton(): void
    {
        $this->connection()->insert('quire.newsletter_subscriber', ['email' => 'ada@example.test', 'status' => 'subscribed', 'source' => 'footer', 'wording' => 'x', 'created_at' => '2026-12-01 10:00:00+00']);
        $this->requestReport('ada@example.test', ticked: true);
        $this->jobs();

        self::assertCount(1, $this->mails());
        self::assertStringNotContainsString('You also asked for the newsletter', (string) $this->mails()[0]->getTextBody());
        self::assertSame('subscribed', $this->statusOf('ada@example.test'));
        self::assertSame('footer', $this->connection()->fetchOne('SELECT source FROM quire.newsletter_subscriber'), 'What they agreed to first stays.');
    }

    public function testAFormThatMailsNothingGetsAConfirmMailOfItsOwn(): void
    {
        $form = new Crawler($this->service(FormRenderer::class)->render('ask'));
        $this->clock->modify('+5 seconds');
        $this->client->request('POST', '/forms/ask', ['token' => (string) $form->filter('input[name="token"]')->attr('value'), 'back' => '/', 'website' => '', 'fields' => ['email' => 'ada@example.test', 'question' => 'How?', 'newsletter' => '1']], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'REMOTE_ADDR' => $this->address()]);
        self::assertResponseRedirects();
        $this->jobs();

        $confirm = array_values(array_filter($this->mails(), static fn (\Symfony\Component\Mime\Email $mail): bool => 'ada@example.test' === $mail->getTo()[0]->getAddress()));
        self::assertCount(1, $confirm);
        self::assertSame('Confirm your subscription to the newsletter', $confirm[0]->getSubject());
        self::assertSame('pending', $this->statusOf('ada@example.test'));
    }

    public function testAJobRunTwiceLeavesTheFirstMailsButtonWorking(): void
    {
        $this->requestReport('ada@example.test', ticked: true);
        $link = $this->connection()->fetchOne('SELECT id FROM quire.forms_link');
        \assert(\is_string($link));
        // A retried job (the mail was sent, then the worker died before it was acknowledged)
        $this->service(\Symfony\Component\Messenger\MessageBusInterface::class)->dispatch(new \Quire\Forms\Internal\Job\SendDownloadLink($link));
        $this->jobs();

        $mails = $this->mails();
        self::assertCount(2, $mails);
        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_subscriber'), 'Signed up once.');

        $this->client->request('POST', $this->confirmLink($mails[0]), [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertSame('subscribed', $this->statusOf('ada@example.test'));
    }

    public function testTheDownloadGoesOutWhenTheNewsletterFailsInTheDatabase(): void
    {
        // A real failure in SQL, inside the transaction the test (like any caller) runs in
        $this->connection()->executeStatement(<<<'SQL'
            CREATE FUNCTION pg_temp.refuse() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'refused'; END $$;
            CREATE TRIGGER refuse BEFORE INSERT ON quire.newsletter_subscriber FOR EACH ROW EXECUTE FUNCTION pg_temp.refuse();
            SQL);

        $this->requestReport('ada@example.test', ticked: true);
        $this->jobs();

        $mails = $this->mails();
        self::assertCount(1, $mails, 'The download still goes out.');
        self::assertStringContainsString('/forms/download/', (string) $mails[0]->getTextBody());
        self::assertStringNotContainsString('You also asked for the newsletter', (string) $mails[0]->getTextBody());
        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_submission'), 'And the transaction is still usable.');
    }

    private function requestReport(string $email, bool $ticked): void
    {
        $item = $this->publication();
        $form = new Crawler($this->service(FormRenderer::class)->render('report', $item->id));
        $this->clock->modify('+5 seconds');
        $fields = ['email' => $email, ...$ticked ? ['newsletter' => '1'] : []];
        $this->client->request('POST', '/forms/report', ['token' => (string) $form->filter('input[name="token"]')->attr('value'), 'back' => '/', 'website' => '', 'target' => $item->id, 'fields' => $fields], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'REMOTE_ADDR' => $this->address()]);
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
}
