<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Psr\Clock\ClockInterface;
use Quire\Audit\AuditLog;
use Quire\PersonalData\AddressFingerprints;
use Quire\PersonalData\EmailAddress;
use Quire\PersonalData\ErasePage;
use Quire\PersonalData\ExportGroup;
use Quire\PersonalData\ExportPage;
use Quire\PersonalData\Internal\AccountData;
use Quire\PersonalData\Internal\MailData;
use Quire\PersonalData\Internal\PersonalDataKey;
use Quire\PersonalData\Internal\PersonalDataRegistry;
use Quire\PersonalData\Internal\PersonalDataRequests;
use Quire\PersonalData\PersonalDataEraserInterface;
use Quire\PersonalData\PersonalDataExporterInterface;
use Quire\Testing\ExtensionTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Mime\Email;

/**
 * Requests for a person's data: every package's exporters and erasers, run page by page, with the
 * address forgotten once a request ends, and no one else's data in an export.
 */
final class PersonalDataTest extends ExtensionTestCase
{
    public function testAddressesAreMatchedAsTheSamePersonWhateverTheirCase(): void
    {
        self::assertSame('ada@example.org', EmailAddress::parse("  Ada@Example.ORG\n")->value);
        self::assertSame('zoë@example.org', EmailAddress::parse("Zo\u{0065}\u{0308}@example.org")->value, 'In NFC.');

        foreach (['', 'ada', 'ada@', '@example.org', 'a b@example.org', "ada@exa\u{0000}mple.org", 'ada@example'] as $invalid) {
            try {
                EmailAddress::parse($invalid);
                self::fail(\sprintf('"%s" is refused.', $invalid));
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function testAddressFingerprintsAreKeyedWithTheSitesKeyAndOnePerPurpose(): void
    {
        $fingerprints = new AddressFingerprints($this->service(PersonalDataKey::class));
        $ada = EmailAddress::parse('Ada@Example.org');
        $one = $fingerprints->of($ada, 'acme-crm.blocked');

        self::assertSame(32, \strlen($one));
        self::assertSame($one, $fingerprints->of(EmailAddress::parse('ada@example.org'), 'acme-crm.blocked'), 'The same person whatever the case.');
        self::assertNotSame($one, $fingerprints->of($ada, 'acme-crm.other'), 'One list can\'t be matched against another\'s.');
        self::assertNotSame($one, $this->service(PersonalDataKey::class)->fingerprint($ada), 'Nor against core\'s own.');
        self::assertNotSame($one, hash_hmac('sha256', "purpose:acme-crm.blocked\nada@example.org", self::getContainer()->getParameter('kernel.secret'), true), 'Not the app secret, which is rotated.');

        foreach (['', 'blocked', 'Acme.blocked', "acme.blocked\nx", "acme.blocked\n"] as $purpose) {
            try {
                $fingerprints->of($ada, $purpose);
                self::fail('Refused: '.$purpose);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('starts with the extension\'s ID', $e->getMessage());
            }
        }
    }

    public function testCoresPartsAreRegistered(): void
    {
        $registry = $this->service(PersonalDataRegistry::class);

        self::assertSame([AccountData::ID, MailData::ID], array_keys($registry->exporters()));
        self::assertSame([AccountData::ID, MailData::ID], array_keys($registry->erasers()));
    }

    public function testAnInvalidOrTakenIdIsRefused(): void
    {
        try {
            new PersonalDataRegistry([$this->exporter('orders', 1)], []);
            self::fail('Refused.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('isn\'t a valid ID', $e->getMessage());
        }

        $this->expectExceptionMessageIsOrContains('Two services take part in personal data requests as "acme.orders"');
        new PersonalDataRegistry([$this->exporter('acme.orders', 1), $this->exporter('acme.orders', 1)], []);
    }

    public function testTheAccountIsExported(): void
    {
        $ada = $this->createUser('Ada Lovelace', ['editor'], email: 'Ada@Example.org');
        $this->content('post', 'Notes on the engine')->by($ada)->create();

        $document = $this->export('ada@example.org');

        self::assertSame('ada-lovelace', $document[AccountData::ID]['Profile'][0]['username'] ?? null);
        self::assertSame('Notes on the engine', $document[AccountData::ID]['Content they are the author of'][0]['title'] ?? null);
    }

    /**
     * An export holds the person's own data only: an admin's activity says what they did to which kind
     * of thing, never to whom.
     */
    public function testAnAdminsExportHoldsNoTraceOfThePeopleTheyActedOn(): void
    {
        $admin = $this->createUser('Grace Hopper', ['admin'], email: 'grace@example.org');
        $other = $this->createUser('Katherine Johnson', ['editor'], username: 'kjohnson', email: 'katherine@example.org');
        $this->service(AuditLog::class)->record('user.roles_changed', 'user', $other->id, $other->displayName, ['email' => 'katherine@example.org', 'username' => 'kjohnson', 'roles' => ['editor']], actorId: $admin->id);

        $json = json_encode($this->export('grace@example.org'), \JSON_THROW_ON_ERROR);

        self::assertStringContainsString('user.roles_changed', $json);
        self::assertStringContainsString($other->id, $json, 'Which account, by ID: the site\'s own reference.');

        foreach (['Katherine', 'katherine@example.org', 'kjohnson'] as $trace) {
            self::assertStringNotContainsString($trace, $json);
        }
    }

    public function testAnAccountIsKeptForAnAdminAndTheRequestStaysOpen(): void
    {
        $this->createUser('Ada Lovelace', email: 'ada@example.org');
        $requests = $this->service(PersonalDataRequests::class);
        $id = $requests->create(PersonalDataRequests::ERASE, EmailAddress::parse('ada@example.org'), PersonalDataRequests::BY_OPERATOR, null, null);

        self::assertSame(PersonalDataRequests::NEEDS_ADMIN, $requests->run($id));

        self::assertSame('ada@example.org', $requests->get($id)['email'], 'Open, so kept for the admin.');
        $accounts = $this->part($requests, $id, AccountData::ID);
        self::assertSame(1, $accounts['retained'] ?? null);
        self::assertTrue($accounts['needsAdmin'] ?? null);
        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.app_user WHERE email = ?', ['ada@example.org']));
    }

    public function testQueuedEmailsToTheAddressAreFoundByFingerprintAndErased(): void
    {
        /** @var TransportInterface $transport */
        $transport = self::getContainer()->get('messenger.transport.quire');
        $transport->send(new Envelope(new SendEmailMessage(new Email()->from('site@example.org')->to('Ada@example.org')->subject('Your download')->text('Hello'))));
        $transport->send(new Envelope(new SendEmailMessage(new Email()->from('site@example.org')->to('grace@example.org')->subject('Someone else\'s')->text('Hello'))));

        $headers = $this->connection()->fetchOne("SELECT headers FROM quire.job WHERE headers LIKE '%Recipients%' ORDER BY id LIMIT 1");
        self::assertIsString($headers);
        self::assertStringNotContainsString('ada@example.org', strtolower($headers), 'A fingerprint, not the address.');

        $document = $this->export('ada@example.org');
        $items = $document[MailData::ID]['Emails not sent yet'] ?? [];
        self::assertCount(1, $items);
        self::assertSame(['Your download', 'waiting'], [$items[0]['subject'] ?? null, $items[0]['state'] ?? null]);

        $page = $this->service(MailData::class)->erase(EmailAddress::parse('ada@example.org'), 1);

        self::assertSame(1, $page->removed);
        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.job'), 'The other person\'s stays.');
    }

    public function testARequestRunsPageByPageAndResumesWhereItStopped(): void
    {
        $requests = $this->requests([$this->exporter('acme.orders', 3)], []);
        $id = $requests->create(PersonalDataRequests::EXPORT, EmailAddress::parse('ada@example.org'), PersonalDataRequests::BY_OPERATOR, null, null);

        self::assertSame(PersonalDataRequests::RUNNING, $requests->run($id, pages: 2), 'Stopped, as a crash would.');
        self::assertSame(2, $this->part($requests, $id, 'acme.orders')['page'] ?? null);

        self::assertSame(PersonalDataRequests::DONE, $requests->run($id));
        self::assertSame(['order 1', 'order 2', 'order 3'], array_column($requests->exportDocument($id)['acme.orders']['groups'][0]['items'], 'name'), 'Each page once.');
    }

    public function testAFailingPartFailsTheRequestAndARerunResumesIt(): void
    {
        $flaky = $this->eraser('acme.orders', failOnce: true);
        $requests = $this->requests([], [$this->eraser('acme.newsletter'), $flaky]);
        $id = $requests->create(PersonalDataRequests::ERASE, EmailAddress::parse('ada@example.org'), PersonalDataRequests::BY_OPERATOR, null, null);

        self::assertSame(PersonalDataRequests::FAILED, $requests->run($id));
        self::assertTrue($this->part($requests, $id, 'acme.newsletter')['done'] ?? null, 'The others\' progress stays.');
        self::assertSame(\RuntimeException::class, $this->part($requests, $id, 'acme.orders')['error'] ?? null, 'The kind of failure, not its message: that could hold the address.');

        self::assertSame(PersonalDataRequests::DONE, $requests->run($id));
        self::assertSame(1, $this->part($requests, $id, 'acme.newsletter')['removed'] ?? null, 'Not erased twice.');
    }

    public function testAnEndedRequestForgetsTheAddressAndKeepsItsFingerprint(): void
    {
        $requests = $this->service(PersonalDataRequests::class);
        $id = $requests->create(PersonalDataRequests::ERASE, EmailAddress::parse('nobody@example.org'), PersonalDataRequests::BY_OPERATOR, null, null);
        self::assertSame(PersonalDataRequests::DONE, $requests->run($id));
        self::assertSame('nobody@example.org', $requests->get($id)['email'], 'Kept until the person has the result.');

        $requests->end($id, PersonalDataRequests::DONE);

        $row = $this->connection()->fetchAssociative("SELECT email, encode(email_hmac, 'hex') AS hmac, progress::text AS progress FROM quire.personal_data_request WHERE id = ?", [$id]);
        self::assertIsArray($row);
        self::assertNull($row['email']);
        self::assertSame(bin2hex($this->service(PersonalDataKey::class)->fingerprint(EmailAddress::parse('Nobody@example.org'))), $row['hmac']);

        $audit = json_encode($this->audited(), \JSON_THROW_ON_ERROR);
        self::assertStringContainsString($id, $audit);
        self::assertIsString($row['progress']);
        self::assertStringNotContainsString('nobody@example.org', $audit.$row['progress']);
    }

    public function testFindingAnAccountByAddressUsesItsIndex(): void
    {
        // The tables are small in tests; with sequential scans off, the plan shows whether an index fits.
        $this->connection()->executeStatement('SET LOCAL enable_seqscan = off');
        $plan = fn (string $sql): string => implode("\n", array_filter($this->connection()->fetchFirstColumn('EXPLAIN '.$sql), is_string(...)));

        self::assertStringContainsString('user_token_email_idx', $plan("SELECT selector FROM quire.user_token WHERE lower(email) = 'ada@example.org'"));
        self::assertStringContainsString('app_user_email_idx', $plan("SELECT id FROM quire.app_user WHERE lower(email) = 'ada@example.org'"));
    }

    public function testTheCommandsExportAndErase(): void
    {
        $this->createUser('Ada Lovelace', email: 'ada@example.org');
        $kernel = self::$kernel;
        self::assertInstanceOf(KernelInterface::class, $kernel);
        $application = new \Symfony\Bundle\FrameworkBundle\Console\Application($kernel);

        $export = new CommandTester($application->find('quire:personal-data:export'));
        self::assertSame(0, $export->execute(['email' => 'Ada@example.org']));
        $json = json_decode($export->getDisplay(), true);
        self::assertIsArray($json);
        self::assertArrayHasKey(AccountData::ID, $json);

        $erase = new CommandTester($application->find('quire:personal-data:erase'));
        $erase->setInputs(['yes']);
        self::assertSame(0, $erase->execute(['email' => 'ada@example.org']));
        self::assertStringContainsString('an admin must act on it', $erase->getDisplay());

        self::assertSame(2, $export->execute(['email' => 'not an address']));
    }

    /**
     * The export, per part and group, its rows.
     *
     * @return array<string, array<string, list<array<mixed>>>>
     */
    private function export(string $email): array
    {
        $requests = $this->service(PersonalDataRequests::class);
        $id = $requests->create(PersonalDataRequests::EXPORT, EmailAddress::parse($email), PersonalDataRequests::BY_OPERATOR, null, null);
        self::assertSame(PersonalDataRequests::DONE, $requests->run($id));
        $export = [];

        foreach ($requests->exportDocument($id) as $part => $data) {
            foreach ($data['groups'] as $group) {
                $export[$part][$group['label']] = array_values(array_filter($group['items'], is_array(...)));
            }
        }

        return $export;
    }

    /**
     * One part's progress in a request.
     *
     * @return array<mixed>
     */
    private function part(PersonalDataRequests $requests, string $id, string $part): array
    {
        $state = $requests->get($id)['progress'][$part] ?? null;
        self::assertIsArray($state);

        return $state;
    }

    /**
     * @param list<PersonalDataExporterInterface> $exporters
     * @param list<PersonalDataEraserInterface>   $erasers
     */
    private function requests(array $exporters, array $erasers): PersonalDataRequests
    {
        return new PersonalDataRequests($this->connection(), new PersonalDataRegistry($exporters, $erasers), $this->service(PersonalDataKey::class), $this->service(AuditLog::class), $this->service(ClockInterface::class));
    }

    private function exporter(string $id, int $pages): PersonalDataExporterInterface
    {
        return new readonly class($id, $pages) implements PersonalDataExporterInterface {
            public function __construct(private string $id, private int $pages)
            {
            }

            public function id(): string
            {
                return $this->id;
            }

            public function label(): string
            {
                return 'Orders';
            }

            public function export(EmailAddress $email, int $page): ExportPage
            {
                return new ExportPage([new ExportGroup('Orders', [['name' => 'order '.$page]])], $page >= $this->pages);
            }
        };
    }

    private function eraser(string $id, bool $failOnce = false): PersonalDataEraserInterface
    {
        return new class($id, $failOnce) implements PersonalDataEraserInterface {
            public function __construct(private readonly string $id, private bool $failOnce)
            {
            }

            public function id(): string
            {
                return $this->id;
            }

            public function label(): string
            {
                return 'Orders';
            }

            public function erase(EmailAddress $email, int $page): ErasePage
            {
                if ($this->failOnce) {
                    $this->failOnce = false;

                    throw new \RuntimeException('Connection lost while erasing '.$email);
                }

                return new ErasePage(1);
            }
        };
    }
}
