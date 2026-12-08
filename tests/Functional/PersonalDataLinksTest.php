<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Quire\Http\SiteAddress;
use Quire\Mail\Internal\Postman;
use Quire\Mail\Internal\Transports;
use Quire\Mail\Mailer;
use Quire\PersonalData\EmailAddress;
use Quire\PersonalData\Internal\PersonalDataDelivery;
use Quire\PersonalData\Internal\PersonalDataRequests;
use Quire\PersonalData\Job\PrunePersonalDataRequests;
use Quire\PersonalData\Job\RunPersonalDataRequest;
use Quire\Storage\ObjectStore;
use Quire\Testing\ExtensionTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\Email;

/**
 * The links mailed to a person who asked for their data: confirming runs the request in the
 * background; the export's link works a few times, for a few hours. Opening a link changes nothing.
 */
final class PersonalDataLinksTest extends ExtensionTestCase
{
    use ClockSensitiveTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot();
        self::getContainer()->set(Mailer::class, new Mailer($this->service(Postman::class), new Transports(['smtp://smtp.example.com:587']), $this->service(SiteAddress::class)));
    }

    public function testConfirmingAnExportMailsADownloadLinkThatWorksThreeTimes(): void
    {
        $this->createUser('Ada Lovelace', email: 'ada@example.org');
        $id = $this->request(PersonalDataRequests::EXPORT, 'ada@example.org');

        $confirm = $this->link('personal-data/'.$id.'/confirm/');
        $this->client->request('GET', $confirm);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        self::assertSelectorTextContains('button', 'Yes, send me my data');
        self::assertSame(PersonalDataRequests::AWAITING_CONFIRMATION, $this->requests()->get($id)['status'], 'Opening the link changes nothing.');
        self::assertSame('no-referrer', $this->client->getResponse()->headers->get('Referrer-Policy'));

        $this->client->request('POST', $confirm);
        self::assertSelectorTextContains('h1', 'Request confirmed');
        $this->runJobs();

        $request = $this->requests()->get($id);
        self::assertSame(PersonalDataRequests::DONE, $request['status']);
        self::assertNull($request['email'], 'Forgotten once the link is sent.');

        $download = $this->link('personal-data/'.$id.'/download/');
        $this->client->request('GET', $download);
        self::assertSelectorTextContains('button', 'Download');

        for ($i = 0; $i < PersonalDataRequests::DOWNLOADS; ++$i) {
            $this->client->request('POST', $download);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Content-Type', 'application/zip');
            self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
            self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        }

        $zip = $this->zip($this->client->getInternalResponse()->getContent());
        self::assertStringContainsString('ada-lovelace', $zip['personal-data.json'] ?? '');

        $this->client->request('POST', $download);
        self::assertResponseStatusCodeSame(410, 'Used up.');
        $this->client->request('POST', $confirm);
        self::assertResponseStatusCodeSame(410, 'A confirmation link works once.');
    }

    public function testTheConfirmationMailGoesOutWhetherOrNotTheSiteKnowsTheAddress(): void
    {
        $this->request(PersonalDataRequests::EXPORT, 'stranger@example.org');

        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertSame('Confirm your request for your data on Quire', $message->getSubject());
    }

    public function testAWrongOrOldConfirmationLinkDoesNothing(): void
    {
        $clock = self::mockTime(new \DateTimeImmutable('2026-12-01 10:00:00+00:00'));
        \assert($clock instanceof MockClock);
        $id = $this->request(PersonalDataRequests::ERASE, 'ada@example.org');
        $confirm = $this->link('personal-data/'.$id.'/confirm/');

        $this->client->request('POST', substr($confirm, 0, -4).'AAAA');
        self::assertResponseStatusCodeSame(410);

        $clock->modify('+8 days');
        $this->client->request('POST', $confirm);
        self::assertResponseStatusCodeSame(410);
        self::assertSame(PersonalDataRequests::AWAITING_CONFIRMATION, $this->requests()->get($id)['status']);
    }

    public function testConfirmingAnEraseMailsWhatWasErased(): void
    {
        $id = $this->request(PersonalDataRequests::ERASE, 'nobody@example.org');
        $this->client->request('POST', $this->link('personal-data/'.$id.'/confirm/'));
        $this->runJobs();

        self::assertSame(PersonalDataRequests::DONE, $this->requests()->get($id)['status']);
        $message = self::getMailerMessage(1);
        self::assertInstanceOf(Email::class, $message);
        self::assertSame('Your data on Quire is erased', $message->getSubject());
        self::assertStringContainsString('Account: 0 erased, 0 kept', (string) $message->getTextBody());
    }

    public function testTheCleanUpExpiresRequestsAndDeletesExports(): void
    {
        $clock = self::mockTime(new \DateTimeImmutable('2026-12-01 10:00:00+00:00'));
        \assert($clock instanceof MockClock);
        $unconfirmed = $this->request(PersonalDataRequests::EXPORT, 'grace@example.org');
        $export = $this->request(PersonalDataRequests::EXPORT, 'ada@example.org');
        $this->client->request('POST', $this->link('personal-data/'.$export.'/confirm/'));
        $this->runJobs();
        $object = $this->connection()->fetchOne('SELECT export_object_id FROM quire.personal_data_request WHERE id = ?', [$export]);
        self::assertIsString($object);

        $clock->modify('+8 days');
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new PrunePersonalDataRequests());
        $this->runJobs();

        $request = $this->requests()->get($unconfirmed);
        self::assertSame([PersonalDataRequests::EXPIRED, null], [$request['status'], $request['email']]);
        self::assertFalse($this->connection()->fetchOne('SELECT 1 FROM quire.storage_object WHERE id = ?', [$object]), 'The file is gone, not left for the collector.');
        self::assertNull($this->connection()->fetchOne('SELECT export_object_id FROM quire.personal_data_request WHERE id = ?', [$export]));

        // The same job delivered again after the export expired: no new zip, no mail
        $sent = \count(self::getMailerMessages());
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RunPersonalDataRequest($export));
        $this->runJobs();
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.storage_object WHERE disk = ?', [PersonalDataDelivery::DISK]));
        self::assertNull($this->connection()->fetchOne('SELECT export_object_id FROM quire.personal_data_request WHERE id = ?', [$export]));
        self::assertCount($sent, self::getMailerMessages());
    }

    public function testTheExportedRowsLeaveTheRequestOnceTheZipIsMade(): void
    {
        $this->createUser('Ada Lovelace', email: 'ada@example.org');
        $id = $this->checked(PersonalDataRequests::EXPORT, 'ada@example.org');
        $this->runJobs();

        $progress = $this->requests()->get($id)['progress'];
        self::assertStringNotContainsString('ada-lovelace', (string) json_encode($progress), 'The zip is the only copy.');
        self::assertGreaterThan(0, PersonalDataRequests::counts($progress)['quire.accounts']['exported'] ?? 0, 'The count stays.');
    }

    public function testAttachingTheZipTakesTheRowsOutOfTheRequest(): void
    {
        $this->createUser('Ada Lovelace', email: 'ada@example.org');
        $id = $this->requests()->create(PersonalDataRequests::EXPORT, EmailAddress::parse('ada@example.org'), PersonalDataRequests::BY_ADMIN, 'In person', null);
        $this->requests()->run($id);
        self::assertStringContainsString('ada-lovelace', (string) json_encode($this->requests()->get($id)['progress']));

        $this->requests()->attachExport($id, $this->service(ObjectStore::class)->store(PersonalDataDelivery::DISK, 'zip', 'application/zip')->id);

        $progress = $this->requests()->get($id)['progress'];
        self::assertStringNotContainsString('ada-lovelace', (string) json_encode($progress), 'Before the request ends: a failing mail mustn\'t keep a second copy.');
        self::assertGreaterThan(0, PersonalDataRequests::counts($progress)['quire.accounts']['exported'] ?? 0);
    }

    public function testARetryAfterTheZipWasMadeSendsTheSameZip(): void
    {
        $this->createUser('Ada Lovelace', email: 'ada@example.org');
        $id = $this->checked(PersonalDataRequests::EXPORT, 'ada@example.org');
        $this->runJobs();
        $object = $this->connection()->fetchOne('SELECT export_object_id FROM quire.personal_data_request WHERE id = ?', [$id]);
        self::assertIsString($object);

        // As if the job failed after the zip was attached, before the request ended
        $this->connection()->executeStatement('UPDATE quire.personal_data_request SET email = ? WHERE id = ?', ['ada@example.org', $id]);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RunPersonalDataRequest($id));
        $this->runJobs();

        self::assertSame($object, $this->connection()->fetchOne('SELECT export_object_id FROM quire.personal_data_request WHERE id = ?', [$id]));
        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.storage_object WHERE disk = ?', [PersonalDataDelivery::DISK]), 'No second zip left behind.');
        self::assertStringContainsString('ada-lovelace', $this->zip($this->download($this->link('personal-data/'.$id.'/download/')))['personal-data.json'] ?? '');
        self::assertNull($this->requests()->get($id)['email']);

        // The same job once more, after the request ended: nothing happens
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RunPersonalDataRequest($id));
        $this->runJobs();
        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.storage_object WHERE disk = ?', [PersonalDataDelivery::DISK]));
    }

    public function testARequestStillHoldingAnAddressDaysAfterItRanExpires(): void
    {
        $clock = self::mockTime(new \DateTimeImmutable('2026-12-01 10:00:00+00:00'));
        \assert($clock instanceof MockClock);
        $this->createUser('Ada Lovelace', email: 'ada@example.org');
        $export = $this->requests()->create(PersonalDataRequests::EXPORT, EmailAddress::parse('ada@example.org'), PersonalDataRequests::BY_ADMIN, 'In person', null);
        $waiting = $this->requests()->create(PersonalDataRequests::ERASE, EmailAddress::parse('ada@example.org'), PersonalDataRequests::BY_ADMIN, 'In person', null);

        // Run, but nothing after it: as when making the zip or the mail keeps failing
        self::assertSame(PersonalDataRequests::DONE, $this->requests()->run($export));
        self::assertSame(PersonalDataRequests::NEEDS_ADMIN, $this->requests()->run($waiting));

        $clock->modify('+6 days');
        $this->service(PersonalDataDelivery::class)->prune();
        $before = $this->requests()->get($export);
        self::assertSame('ada@example.org', $before['email'], 'Not before its days are over.');

        $clock->modify('+2 days');
        $this->service(PersonalDataDelivery::class)->prune();

        $request = $this->requests()->get($export);
        self::assertSame([PersonalDataRequests::EXPIRED, null], [$request['status'], $request['email']]);
        self::assertStringNotContainsString('ada-lovelace', (string) json_encode($request['progress']));
        self::assertGreaterThan(0, PersonalDataRequests::counts($request['progress'])['quire.accounts']['exported'] ?? 0);
        self::assertSame('ada@example.org', $this->requests()->get($waiting)['email'], 'A request waiting for an admin keeps its address.');
    }

    public function testAnEraseThatWaitsForAnAdminSaysSo(): void
    {
        $this->createUser('Ada Lovelace', email: 'ada@example.org');
        $this->checked(PersonalDataRequests::ERASE, 'ada@example.org');
        $this->runJobs();

        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertSame('Your data on Quire is partly erased', $message->getSubject());
    }

    /**
     * A request checked by an admin, running in the background.
     */
    private function checked(string $kind, string $email): string
    {
        $id = $this->requests()->create($kind, EmailAddress::parse($email), PersonalDataRequests::BY_ADMIN, 'In person', null);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RunPersonalDataRequest($id));

        return $id;
    }

    private function download(string $link): string
    {
        $this->client->request('POST', $link);
        self::assertResponseIsSuccessful();

        return $this->client->getInternalResponse()->getContent();
    }

    private function requests(): PersonalDataRequests
    {
        return $this->service(PersonalDataRequests::class);
    }

    private function request(string $kind, string $email): string
    {
        $id = $this->requests()->create($kind, EmailAddress::parse($email), null, null, null);
        $this->service(PersonalDataDelivery::class)->sendConfirmation($id);

        return $id;
    }

    /**
     * The path of the link, containing the given part, in the last email sent with one.
     */
    private function link(string $part): string
    {
        foreach (array_reverse(self::getMailerMessages()) as $message) {
            if ($message instanceof Email && 1 === preg_match('#https?://[^/\s]+(/\S*'.preg_quote($part, '#').'[A-Za-z0-9_-]{43})#', (string) $message->getTextBody(), $match)) {
                return $match[1];
            }
        }

        self::fail(\sprintf('No email has a link with "%s".', $part));
    }

    /**
     * @return array<string, string> The zip's files by name
     */
    private function zip(string $bytes): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($path, $bytes);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $files = [];

        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = (string) $zip->getNameIndex($i);
            $files[$name] = (string) $zip->getFromIndex($i);
        }

        $zip->close();
        unlink($path);

        return $files;
    }
}
