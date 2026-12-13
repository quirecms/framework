<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Quire\Action\Actions;
use Quire\Action\Exception\ActionDeniedException;
use Quire\Audit\AuditEntry;
use Quire\Audit\AuditLog;
use Quire\Audit\AuditQuery;
use Quire\Audit\AuditUndo;
use Quire\Http\SiteAddress;
use Quire\Mail\Internal\Postman;
use Quire\Mail\Internal\Transports;
use Quire\Permission\Delegation;
use Quire\Permission\Exception\InvalidRoleException;
use Quire\Permission\Exception\StrictGrantException;
use Quire\Permission\Internal\AccessLock;
use Quire\Permission\Internal\PersonalRoles;
use Quire\Permission\Permissions;
use Quire\Permission\SiteRoles;
use Quire\Permission\StrictGrants;
use Quire\Permission\ViewAs;
use Quire\Settings\SettingAccess;
use Quire\Settings\Settings;
use Quire\Settings\SettingsTransfer;
use Quire\Translation\Labels;
use Quire\User\CreateUser;
use Quire\User\CurrentUser;
use Quire\User\Exception\InvalidUserException;
use Quire\User\Mail\MailSetup;
use Quire\User\Mail\UserMailer;
use Quire\User\Security\Confirmation;
use Quire\User\User;
use Quire\User\UserRepository;
use Quire\User\UserWriter;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Protected permissions are given and taken back one way: with the right to, the password at that moment,
 * an entry that stays and someone told. Every other way refuses them.
 */
final class StrictGrantsTest extends KernelTestCase
{
    use MailerAssertionsTrait;

    private const string PASSWORD = 'correct horse';

    /** A protected ability of core */
    private const string STRICT = 'quire.personal_data.manage';

    private const string CONTACT = 'security@example.net';

    private Connection $connection;

    private Permissions $permissions;

    /** The site's mail transport; the tests' own sends nothing */
    private string $mailerDsn = 'smtp://mail.example.net';

    private ?MailerInterface $mailer = null;

    private LoggerInterface $logger;

    private User $ada;

    private User $kim;

    protected function setUp(): void
    {
        $this->logger = new NullLogger();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        self::getContainer()->get('quire.rate_limiter')->clear();
        $this->permissions = self::getContainer()->get(Permissions::class);
        self::getContainer()->get(Settings::class)->set(StrictGrants::CONTACT, self::CONTACT);
        $this->ada = $this->user('Ada', ['admin']);
        $this->kim = $this->user('Kim', ['editor']);
        $this->ada = $this->give($this->ada, StrictGrants::ABILITY);
        $this->signIn($this->ada);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testGivingItToARole(): void
    {
        $this->grants()->give(self::STRICT, 'editor', self::PASSWORD);

        self::assertSame(['editor'], $this->permissions->rolesWith(self::STRICT));
        $entry = $this->entry('role.strict_granted', 'editor');
        self::assertSame(['ability' => self::STRICT, 'reaches' => 1], $entry->details);
        self::assertSame($this->ada->id, $entry->actorId);
        self::assertSame([self::CONTACT], $this->told());
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertStringContainsString('A protected permission was given', (string) $email->getSubject());
        self::assertStringContainsString('Ada gave everyone with the role “Editor” a protected permission', (string) $email->getTextBody());
        self::assertStringContainsString("One person has it now.\n\nIt happened on", (string) $email->getTextBody());
        self::assertStringContainsString('<p>Ada gave everyone with the role “Editor” a protected permission', (string) $email->getHtmlBody());

        $this->grants()->takeBack(self::STRICT, 'editor', self::PASSWORD);

        self::assertSame([], $this->permissions->rolesWith(self::STRICT));
        self::assertSame(['ability' => self::STRICT, 'reaches' => 0], $this->entry('role.strict_revoked', 'editor')->details);
        self::assertSame([self::CONTACT, self::CONTACT], $this->told());
    }

    public function testGivingItToOnePersonMakesARoleForItAndTakingItBackDeletesIt(): void
    {
        $mo = $this->user('Mo', ['member']);
        $role = self::getContainer()->get(PersonalRoles::class)->nameFor(self::STRICT);
        $this->grants()->giveTo($this->kim, self::STRICT, self::PASSWORD);

        self::assertSame([$role], $this->permissions->rolesWith(self::STRICT));
        self::assertSame([self::STRICT], $this->permissions->abilitiesOf($role));
        self::assertTrue($this->fresh($this->kim)->hasRole($role));
        self::assertTrue($this->fresh($this->kim)->hasRole('editor'), 'What they had stays.');
        self::assertSame(['added' => [$role], 'removed' => [], 'abilities' => [self::STRICT]], $this->sorted($this->entry('user.strict_roles_changed', $this->kim->id)->details, ['added', 'removed', 'abilities']));

        $this->grants()->giveTo($mo, self::STRICT, self::PASSWORD);
        self::assertCount(1, $this->entries('role.strict_granted', $role), 'The next person gets the same role.');

        $this->grants()->takeBackFrom($this->kim, self::STRICT, self::PASSWORD);
        self::assertTrue($this->permissions->hasRole($role), 'Mo still has it.');
        $this->grants()->takeBackFrom($mo, self::STRICT, self::PASSWORD);
        self::assertFalse($this->permissions->hasRole($role));
        self::assertCount(1, $this->entries('role.strict_revoked', $role));
    }

    public function testARoleMadeForItIsntUsedOnceItGivesSomethingElse(): void
    {
        $this->grants()->giveTo($this->kim, self::STRICT, self::PASSWORD);
        $role = self::getContainer()->get(PersonalRoles::class)->nameFor(self::STRICT);
        $this->permissions->grant($role, ['quire.users.manage']);

        $this->refused(StrictGrantException::TARGET, fn () => $this->grants()->giveTo($this->user('Mo', []), self::STRICT, self::PASSWORD));
        $this->refused(StrictGrantException::TARGET, fn () => $this->grants()->takeBackFrom($this->kim, self::STRICT, self::PASSWORD));
        self::assertTrue($this->permissions->hasRole($role));
    }

    public function testGivingSomeoneARoleThatHasIt(): void
    {
        $this->permissions->grant('editor', [self::STRICT]);
        $mo = $this->user('Mo', []);
        $this->grants()->giveRole($mo, 'editor', self::PASSWORD);

        self::assertTrue($this->fresh($mo)->hasRole('editor'));
        self::assertSame(['editor'], $this->entry('user.strict_roles_changed', $mo->id)->details['added']);
        self::assertSame([], $this->entries('user.roles_changed', $mo->id), 'One entry.');
        self::assertSame([self::CONTACT], $this->told());

        $this->grants()->takeRoleBack($mo, 'editor', self::PASSWORD);
        self::assertFalse($this->fresh($mo)->hasRole('editor'));
    }

    public function testWhoGivesARoleTakesItBackWithoutHoldingWhatItGives(): void
    {
        $this->role('secretary', [self::STRICT]);
        $this->role('archivist', [self::STRICT]);
        self::assertFalse($this->permissions->allows($this->ada->roles, self::STRICT));
        $this->grants()->giveRole($this->kim, 'secretary', self::PASSWORD);

        // Someone who has it now is still beyond them for anything else
        self::assertTrue($this->grants()->mayGiveRole($this->fresh($this->kim), 'secretary'));
        self::assertFalse($this->grants()->mayGiveRole($this->fresh($this->kim), 'archivist'));
        $this->grants()->takeRoleBack($this->kim, 'secretary', self::PASSWORD);
        self::assertFalse($this->fresh($this->kim)->hasRole('secretary'));
    }

    public function testARoleIsntTakenBackFromSomeoneWhoHasMoreOfTheRest(): void
    {
        $this->role('steward', ['quire.users.manage']);
        $this->role('secretary', [self::STRICT]);
        $this->role('clerk', ['quire.extensions.manage']);
        $writer = self::getContainer()->get(UserWriter::class);
        // Not an admin, who has everything that isn't protected
        $this->signIn($this->give($this->user('Mia', ['steward']), StrictGrants::ABILITY));
        $writer->setRoles($this->kim->id, ['member']);
        $this->grants()->giveRole($this->fresh($this->kim), 'secretary', self::PASSWORD);
        self::assertTrue($this->grants()->mayGiveRole($this->fresh($this->kim), 'secretary'));

        $writer->setRoles($this->kim->id, ['secretary', 'clerk']);
        self::assertFalse($this->grants()->mayGiveRole($this->fresh($this->kim), 'secretary'));
        self::assertFalse($this->grants()->mayGive('quire.settings.manage'), 'Only protected ones.');
        $this->expectException(StrictGrantException::class);
        $this->grants()->takeRoleBack($this->fresh($this->kim), 'secretary', self::PASSWORD);
    }

    public function testGivingThemOutStandsInForNothingElseARoleGives(): void
    {
        $this->role('secretary', [self::STRICT, 'quire.extensions.manage']);
        $giver = $this->user('Gia', ['member']);
        $this->role('people', ['quire.admin.access', 'quire.users.manage']);
        self::getContainer()->get(UserWriter::class)->changeRoles($giver->id, ['people'], []);
        self::getContainer()->get(PersonalRoles::class)->give($giver, StrictGrants::ABILITY);
        $this->signIn($this->fresh($giver));

        $this->refused(StrictGrantException::DENIED, fn () => $this->grants()->giveRole($this->user('Mo', []), 'secretary', self::PASSWORD));
        $this->permissions->revoke('secretary', ['quire.extensions.manage']);
        $mo = $this->user('Moe', []);
        $this->grants()->giveRole($mo, 'secretary', self::PASSWORD);
        self::assertTrue($this->fresh($mo)->hasRole('secretary'));

        // It's no right to what they can't do themselves: not to manage, nor to see as, someone who can
        self::assertSame([self::STRICT], self::getContainer()->get(Delegation::class)->beyond($this->fresh($giver), $this->fresh($mo)));
        self::assertNotNull(self::getContainer()->get(ViewAs::class)->refusal($this->fresh($mo)));
    }

    /**
     * @param \Closure(self): void $given
     */
    #[DataProvider('refusals')]
    public function testEachStepAloneRefusesIt(string $reason, \Closure $given, string $password = self::PASSWORD, string $role = 'editor'): void
    {
        $given($this);

        $this->refused($reason, fn () => $this->grants()->give(self::STRICT, $role, $password));
        self::assertSame([], $this->permissions->rolesWith(self::STRICT));
        self::assertSame([], $this->entries('role.strict_granted', $role));
        self::assertSame([], $this->told());
    }

    /**
     * @return iterable<string, array{0: string, 1: \Closure(self): void, 2?: string, 3?: string}>
     */
    public static function refusals(): iterable
    {
        yield 'an admin who may not' => [StrictGrantException::DENIED, static fn (self $test) => $test->signIn($test->user('Noor', ['admin']))];
        yield 'no contact' => [StrictGrantException::NO_CONTACT, static fn () => self::getContainer()->get(Settings::class)->restoreDefault(StrictGrants::CONTACT)];
        yield 'no mail' => [StrictGrantException::NO_MAIL, static function (self $test): void {
            $test->mailerDsn = 'null://null';
        }];
        yield 'another password' => [StrictGrantException::WRONG_PASSWORD, static fn (): null => null, 'another horse'];
        yield 'none, though they confirmed it\'s them a second ago' => [StrictGrantException::WRONG_PASSWORD, static function (): void {
            self::assertTrue(self::getContainer()->get(Confirmation::class)->confirm(self::PASSWORD));
        }, ''];
        yield 'no password to ask for' => [StrictGrantException::NO_PASSWORD, static function (self $test): void {
            self::getContainer()->get(UserWriter::class)->changePassword($test->ada->id, null);
            $test->signIn($test->fresh($test->ada));
        }];
        yield 'everyone' => [StrictGrantException::TARGET, static fn (): null => null, self::PASSWORD, 'guest'];
        yield 'whoever registers' => [StrictGrantException::TARGET, static fn (): null => null, self::PASSWORD, 'member'];
        yield 'a role that isn\'t there' => [StrictGrantException::TARGET, static fn (): null => null, self::PASSWORD, 'nobody'];
    }

    public function testOnlyProtectedPermissionsGoThisWay(): void
    {
        $this->refused(StrictGrantException::TARGET, fn () => $this->grants()->give('quire.users.manage', 'editor', self::PASSWORD));
        $this->refused(StrictGrantException::TARGET, fn () => $this->grants()->giveTo($this->kim, 'quire.users.manage', self::PASSWORD));
        $this->refused(StrictGrantException::TARGET, fn () => $this->grants()->giveRole($this->kim, 'translator', self::PASSWORD));
    }

    public function testWhoLostTheRightMeanwhileIsRefused(): void
    {
        // As another request would, after Ada's read who she is
        $this->connection->executeStatement("UPDATE quire.app_user SET roles = '{admin}' WHERE id = ?", [$this->ada->id]);
        $this->signIn($this->ada->withRoles(['admin', self::getContainer()->get(PersonalRoles::class)->nameFor(StrictGrants::ABILITY)]));

        $this->refused(StrictGrantException::DENIED, fn () => $this->grants()->give(self::STRICT, 'editor', self::PASSWORD));
        self::assertSame([], $this->permissions->rolesWith(self::STRICT));
    }

    public function testWithoutItsEntryNothingIsGivenAndTheQueuedEmailsAreGone(): void
    {
        // The real queue: the emails wait in the database
        $queue = self::getContainer()->get('messenger.transport.quire');
        $bus = new MessageBus([new SendMessageMiddleware(new SendersLocator(['*' => ['quire']], new ServiceLocator(['quire' => static fn (): object => $queue])))]);
        $this->mailer = new Mailer(new NullTransport(), $bus);
        $waiting = fn (): int => (int) (is_numeric($count = $this->connection->fetchOne('SELECT count(*) FROM quire.job')) ? $count : 0);
        $before = $waiting();

        // An entry of the same, earlier in the request, doesn't stand in for it
        $this->grants()->give(self::STRICT, 'editor', self::PASSWORD);
        self::assertSame($before + 1, $waiting(), 'Queued on the connection of the change.');
        $this->grants()->takeBack(self::STRICT, 'editor', self::PASSWORD);
        $before = $waiting();

        $this->connection->executeStatement('ALTER TABLE quire.audit_entry RENAME TO audit_entry_gone');
        $this->refused(StrictGrantException::NOT_RECORDED, fn () => $this->grants()->give(self::STRICT, 'editor', self::PASSWORD));
        $this->refused(StrictGrantException::NOT_RECORDED, fn () => $this->grants()->giveTo($this->kim, self::STRICT, self::PASSWORD));

        self::assertSame($before, $waiting());
        self::assertSame([], $this->permissions->rolesWith(self::STRICT));
        self::assertSame(['editor'], $this->fresh($this->kim)->roles);
    }

    public function testTakingBackNeedsNobodyToTell(): void
    {
        $this->permissions->grant('editor', [self::STRICT]);
        self::getContainer()->get(Settings::class)->restoreDefault(StrictGrants::CONTACT);
        $this->mailerDsn = 'null://null';

        $this->refused(StrictGrantException::WRONG_PASSWORD, fn () => $this->grants()->takeBack(self::STRICT, 'editor', 'another horse'));
        $this->grants()->takeBack(self::STRICT, 'editor', self::PASSWORD);

        self::assertSame([], $this->permissions->rolesWith(self::STRICT));
        $this->entry('role.strict_revoked', 'editor');
    }

    /**
     * @param class-string<\Throwable> $given
     */
    #[DataProvider('mailProblems')]
    public function testWhenTheEmailsFailNothingIsGivenButItsStillTakenBack(\Throwable $problem, string $given): void
    {
        $this->mailer = new readonly class($problem) implements MailerInterface {
            public function __construct(private \Throwable $problem)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                throw $this->problem;
            }
        };

        try {
            $this->grants()->give(self::STRICT, 'editor', self::PASSWORD);
            self::fail('Given.');
        } catch (\RuntimeException $e) {
            self::assertInstanceOf($given, $e);
        }

        self::assertSame([], $this->permissions->rolesWith(self::STRICT));
        self::assertSame([], $this->entries('role.strict_granted', 'editor'));

        $this->permissions->grant('editor', [self::STRICT]);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::once())->method('error');
        $this->grants()->takeBack(self::STRICT, 'editor', self::PASSWORD);

        self::assertSame([], $this->permissions->rolesWith(self::STRICT));
        $this->entry('role.strict_revoked', 'editor');
    }

    /**
     * @return iterable<string, array{\Throwable, class-string<\Throwable>}>
     */
    public static function mailProblems(): iterable
    {
        yield 'the mail server' => [new TransportException('Connection refused'), StrictGrantException::class];
        yield 'anything else, e.g. a theme\'s template' => [new \RuntimeException('A broken template'), \RuntimeException::class];
    }

    public function testTheContactIsToldEvenWhenItsTheirOwnAddressAndSoAreTheOthers(): void
    {
        $noor = $this->user('Noor', ['admin']);
        self::getContainer()->get(PersonalRoles::class)->give($noor, StrictGrants::ABILITY);
        self::getContainer()->get(Settings::class)->set(StrictGrants::CONTACT, (string) $this->ada->email);

        $this->grants()->give(self::STRICT, 'editor', self::PASSWORD);

        self::assertSame([$this->ada->email, $noor->email], $this->told());
    }

    public function testTheLastOneWhoGivesThemOutStays(): void
    {
        $users = self::getContainer()->get(UserWriter::class);
        $role = self::getContainer()->get(PersonalRoles::class)->nameFor(StrictGrants::ABILITY);
        // Not the last admin, which is refused on its own
        $noor = $this->user('Noor', ['admin']);
        $ways = [
            'suspend' => fn () => $users->suspend($this->ada->id),
            'delete' => fn () => $users->delete($this->ada->id),
            'take the role' => fn () => $users->changeRoles($this->ada->id, [], [$role]),
            'set the roles' => fn () => $users->setRoles($this->ada->id, ['admin']),
            'revoke' => fn () => $this->permissions->revoke($role, [StrictGrants::ABILITY]),
            'reset' => fn () => $this->permissions->restoreDefaults(),
            'delete the role' => static fn () => self::getContainer()->get(SiteRoles::class)->delete($role),
            'the flow' => fn () => $this->grants()->takeBackFrom($this->ada, StrictGrants::ABILITY, self::PASSWORD),
        ];

        foreach ($ways as $way => $do) {
            try {
                $do();
                self::fail($way);
            } catch (InvalidUserException|InvalidRoleException|StrictGrantException|\InvalidArgumentException $e) {
                self::assertStringContainsString('Nobody could give out protected permissions any more', $e instanceof InvalidUserException ? implode(' ', $e->violations) : $e->getMessage(), $way);
            }

            self::assertTrue($this->fresh($this->ada)->hasRole($role) && $this->fresh($this->ada)->isActive(), $way);
            self::assertSame([$role], $this->permissions->rolesWith(StrictGrants::ABILITY), $way);
        }

        // With another one, they may go; and a site where nobody is yet manages its users as before
        self::getContainer()->get(PersonalRoles::class)->give($noor, StrictGrants::ABILITY);
        $users->suspend($this->ada->id);
        $this->connection->executeStatement("UPDATE quire.app_user SET roles = '{admin}'");
        self::getContainer()->get(Settings::class)->reset();
        self::assertFalse($users->suspend($this->kim->id)->isActive());
        $users->delete($this->kim->id);
    }

    public function testTheHostApplicationsUsersCanGiveThemOutTooButArentCounted(): void
    {
        $role = self::getContainer()->get(PersonalRoles::class)->nameFor(StrictGrants::ABILITY);
        $lock = new AccessLock($this->connection, self::getContainer()->get(Settings::class), fn (): Permissions => $this->permissions, ['roles' => ['ROLE_OWNER' => [$role]]]);

        self::assertTrue($lock->mappedFromHost([$role, 'editor']));
        self::assertFalse($lock->mappedFromHost(['editor']));
        $suspend = fn (): int|string => $this->connection->executeStatement("UPDATE quire.app_user SET status = 'suspended' WHERE id = ?", [$this->ada->id]);
        self::assertSame(1, $lock->during($suspend), 'An owner there can.');

        $this->expectExceptionMessageIsOrContains('Nobody could give out protected permissions any more');
        $this->connection->executeStatement("UPDATE quire.app_user SET status = 'active' WHERE id = ?", [$this->ada->id]);
        self::getContainer()->get(AccessLock::class)->during($suspend);
    }

    public function testEveryOtherWayRefusesThem(): void
    {
        $this->role('secretary', [self::STRICT]);
        $this->signIn($this->give($this->ada, self::STRICT));
        $actions = self::getContainer()->get(Actions::class);
        $grants = $this->permissions->changes();
        $with = $grants;
        $with['grant'][self::STRICT][] = 'editor';
        $roles = self::getContainer()->get(Settings::class)->get(Permissions::ROLES_SETTING);
        self::assertIsArray($roles);

        foreach ([
            ['role.grant', ['role' => 'editor', 'abilities' => [self::STRICT]]],
            ['role.revoke', ['role' => 'secretary', 'abilities' => [self::STRICT]]],
            ['role.create', ['role' => 'twin', 'label' => 'Twin', 'from' => 'secretary']],
            ['role.delete', ['role' => 'secretary']],
            ['user.change_roles', ['user' => $this->kim->username, 'add' => ['secretary']]],
            ['user.change_roles', ['user' => $this->ada->username, 'remove' => [self::getContainer()->get(PersonalRoles::class)->nameFor(self::STRICT)]]],
            ['user.invite', ['users' => ['friend@example.net'], 'roles' => ['secretary']]],
            ['user.create', ['email' => 'friend@example.net', 'roles' => ['secretary']]],
            ['setting.set', ['setting' => Permissions::SETTING, 'value' => $with]],
            ['setting.set', ['setting' => Permissions::SETTING, 'default' => true]],
            ['setting.set', ['setting' => Permissions::ROLES_SETTING, 'value' => array_diff_key($roles, ['secretary' => true])]],
        ] as [$action, $arguments]) {
            self::assertStringContainsString('rotected permissions', (string) $actions->denied($action, $arguments), $action.' '.json_encode($arguments));
        }

        self::assertStringContainsString('Add them without it, then give them the role.', (string) $actions->denied('user.create', ['email' => 'friend@example.net', 'roles' => ['secretary']]));
        self::assertNull($actions->denied('role.grant', ['role' => 'editor', 'abilities' => ['quire.users.manage']]), 'The rest is as before.');
        self::assertNull($actions->denied('user.change_roles', ['user' => $this->kim->username, 'add' => ['member']]));
        self::assertSame($grants, $this->permissions->changes());
    }

    public function testTheContactIsSetOnTheCommandLineOnly(): void
    {
        $actions = self::getContainer()->get(Actions::class);

        foreach ([['value' => 'ada@attacker.example'], ['default' => true]] as $to) {
            self::assertStringContainsString('on the command line only', (string) $actions->denied('setting.set', ['setting' => StrictGrants::CONTACT, ...$to]));
        }

        $import = self::getContainer()->get(SettingsTransfer::class)->plan([StrictGrants::CONTACT => 'ada@attacker.example']);
        self::assertArrayHasKey(StrictGrants::CONTACT, self::getContainer()->get(SettingAccess::class)->refusals($this->ada, array_map(static fn (array $change): mixed => $change['to'], $import->changes)));

        self::assertSame(1, $this->console('quire:settings:set', ['key' => StrictGrants::CONTACT, 'value' => 'ada, kim']));
        self::assertSame(0, $this->console('quire:settings:set', ['key' => StrictGrants::CONTACT, 'value' => 'desk@example.net']));
        self::assertSame('desk@example.net', $this->grants()->contact());
        self::assertFalse(self::getContainer()->get(AuditUndo::class)->canUndo($this->entry('setting.changed', StrictGrants::CONTACT)));
    }

    public function testTheCommandLineGivesThemAndItsRecorded(): void
    {
        self::assertSame(0, $this->console('quire:permissions:give', ['user' => $this->kim->username, 'ability' => self::STRICT]));
        $role = self::getContainer()->get(PersonalRoles::class)->nameFor(self::STRICT);
        self::assertTrue($this->fresh($this->kim)->hasRole($role));
        self::assertCount(1, $this->entries('role.strict_granted', $role));
        self::assertCount(1, $this->entries('user.strict_roles_changed', $this->kim->id));
        self::assertSame([], $this->told(), 'Whoever runs the site isn\'t watched by it.');

        self::assertSame(0, $this->console('quire:permissions:give', ['user' => $this->kim->username, 'ability' => self::STRICT, '--take-back' => true]));
        self::assertFalse($this->permissions->hasRole($role));
        self::assertSame(1, $this->console('quire:permissions:give', ['user' => $this->kim->username, 'ability' => 'quire.users.manage']));
        self::assertSame(1, $this->console('quire:permissions:give', ['user' => $this->kim->username, 'ability' => 'acme.unknown']));
        self::assertSame(1, $this->console('quire:permissions:give', ['user' => 'nobody', 'ability' => self::STRICT]));
        self::assertSame(1, $this->console('quire:permissions:give', ['user' => $this->ada->username, 'ability' => StrictGrants::ABILITY, '--take-back' => true]), 'The last one.');
        self::assertSame(1, $this->console('quire:permissions:reset', []), 'The last one.');
    }

    public function testTheEntriesStayAndArentUndone(): void
    {
        $this->grants()->giveTo($this->kim, self::STRICT, self::PASSWORD);
        $role = self::getContainer()->get(PersonalRoles::class)->nameFor(self::STRICT);
        $this->permissions->grant('editor', ['quire.users.manage']);
        $entries = [$this->entry('role.strict_granted', $role), $this->entry('user.strict_roles_changed', $this->kim->id)];

        foreach ($entries as $entry) {
            self::assertFalse(self::getContainer()->get(AuditUndo::class)->canUndo($entry));
        }

        self::getContainer()->get(AuditLog::class)->prune(new \DateTimeImmutable('+1 day'));

        self::assertCount(1, $this->entries('role.strict_granted', $role));
        self::assertCount(1, $this->entries('user.strict_roles_changed', $this->kim->id));
        self::assertSame([], $this->entries('role.abilities_changed', 'editor'), 'The others go.');
    }

    public function testWhatChangedSinceItWasAskedIsAskedAgain(): void
    {
        $this->role('desk', []);
        $this->signIn($this->give($this->ada, self::STRICT));
        $own = self::getContainer()->get(PersonalRoles::class)->nameFor(self::STRICT);
        $actions = self::getContainer()->get(Actions::class);
        // Loads the settings and permissions of this request, then another one gives the role more
        self::assertNull($actions->denied('user.change_roles', ['user' => $this->kim->username, 'add' => ['desk']]));
        $changes = $this->permissions->changes();
        $changes['grant'][self::STRICT] = [$own, 'desk'];
        $this->connection->executeStatement('UPDATE quire.setting SET value = ? WHERE name = ?', [json_encode($changes, \JSON_THROW_ON_ERROR), Permissions::SETTING]);

        try {
            $actions->run('user.change_roles', ['user' => $this->kim->username, 'add' => ['desk']]);
            self::fail('Given.');
        } catch (ActionDeniedException $e) {
            self::assertStringContainsString('rotected permissions', $e->getMessage());
        }

        self::assertFalse($this->fresh($this->kim)->hasRole('desk'));

        // The whole value that was fine when it was asked would take it away again
        $this->permissions->revoke('desk', [self::STRICT]);
        $asked = $this->permissions->changes();
        self::assertNull($actions->denied('setting.set', ['setting' => Permissions::SETTING, 'value' => $asked]));
        $this->connection->executeStatement('UPDATE quire.setting SET value = ? WHERE name = ?', [json_encode($changes, \JSON_THROW_ON_ERROR), Permissions::SETTING]);

        try {
            $actions->run('setting.set', ['setting' => Permissions::SETTING, 'value' => $asked]);
            self::fail('Set.');
        } catch (ActionDeniedException $e) {
            self::assertStringContainsString('rotected permissions', $e->getMessage());
        }

        self::assertSame([$own, 'desk'], $this->permissions->rolesWith(self::STRICT));
    }

    /**
     * @param \Closure(self): void $give
     */
    #[DataProvider('waysToGiveOnePerson')]
    public function testWhoHadARoleOfThatNameBeforeDoesntGetIt(\Closure $give): void
    {
        $name = self::getContainer()->get(PersonalRoles::class)->nameFor(self::STRICT);
        $actions = self::getContainer()->get(Actions::class);
        $settings = self::getContainer()->get(Settings::class);
        $roles = $settings->get(Permissions::ROLES_SETTING);
        $mallory = $this->user('Mallory', ['admin']);
        $this->signIn($mallory);
        // Anyone who changes roles can make one with the name, and remove it in a way that leaves it with its users
        $actions->run('role.create', ['role' => $name, 'label' => 'Innocent']);
        $actions->run('user.change_roles', ['user' => $mallory->username, 'add' => [$name]]);
        $actions->run('user.change_roles', ['user' => $this->kim->username, 'add' => [$name]]);
        $actions->run('setting.set', ['setting' => Permissions::ROLES_SETTING, 'value' => $roles]);
        self::assertFalse($this->permissions->hasRole($name));
        self::assertTrue($this->fresh($mallory)->hasRole($name));

        $this->signIn($this->ada);
        $give($this);

        self::assertTrue($this->permissions->allows($this->fresh($this->kim)->roles, self::STRICT), 'Who had the name, too.');
        self::assertFalse($this->fresh($mallory)->hasRole($name));
        self::assertFalse($this->permissions->allows($this->fresh($mallory)->roles, self::STRICT));
        self::assertSame(0, $this->entry('role.strict_granted', $name)->details['reaches'] ?? null, 'Nobody has it through the old name; the next entry names who gets it.');
        self::assertSame([$name], $this->entry('user.strict_roles_changed', $this->kim->id)->details['added'] ?? null);
    }

    /**
     * @return iterable<string, array{\Closure(self): void}>
     */
    public static function waysToGiveOnePerson(): iterable
    {
        yield 'the flow' => [static function (self $test): void {
            $test->grants()->giveTo($test->fresh($test->kim), self::STRICT, self::PASSWORD);
        }];
        yield 'the command line' => [static function (self $test): void {
            self::assertSame(0, $test->console('quire:permissions:give', ['user' => $test->kim->username, 'ability' => self::STRICT]));
        }];
    }

    public function testARoleWithWhatADisabledExtensionDeclaresIsProtectedToo(): void
    {
        $settings = self::getContainer()->get(Settings::class);
        $this->role('desk', []);
        $this->role('clerk', []);
        $this->permissions->grant('clerk', [self::STRICT]);
        $changes = $this->permissions->changes();
        $changes['grant']['acme-desk.secret'] = ['desk', 'clerk'];
        // Taken away from it, so it doesn't have it once the extension is enabled either
        $changes['revoke']['acme-desk.other'] = ['editor'];
        $settings->set(Permissions::SETTING, $changes);
        $roles = $settings->get(Permissions::ROLES_SETTING);
        self::assertIsArray($roles);
        $ada = $this->give($this->ada, self::STRICT);
        $this->signIn($ada);
        $actions = self::getContainer()->get(Actions::class);
        $had = $this->user('Sam', ['desk']);

        $refused = [
            'given' => ['user.change_roles', ['user' => $this->kim->username, 'add' => ['desk']]],
            'taken away' => ['user.change_roles', ['user' => $had->username, 'remove' => ['desk']]],
            'started with' => ['user.create', ['name' => 'Mo', 'email' => 'mo@example.net', 'roles' => ['desk']]],
            'deleted' => ['role.delete', ['role' => 'desk']],
            'removed by the setting' => ['setting.set', ['setting' => Permissions::ROLES_SETTING, 'value' => array_diff_key($roles, ['desk' => true])]],
        ];

        foreach ($refused as $way => [$action, $input]) {
            $refusal = (string) $actions->denied($action, $input);
            self::assertStringContainsString('acme-desk.secret', $refusal, $way);
            self::assertStringContainsString('Enable the extension it belongs to first', $refusal, $way);
        }

        $this->refused(StrictGrantException::TARGET, fn () => $this->grants()->giveRole($this->kim, 'clerk', self::PASSWORD));
        self::assertNull($actions->denied('user.change_roles', ['user' => $had->username, 'add' => ['editor']]));
        self::assertSame([], $this->permissions->undeclaredAbilitiesOf('editor'), 'Revoked, so not given.');
        $changes['grant']['acme-desk.other'] = ['editor'];
        $settings->set(Permissions::SETTING, $changes);
        self::assertSame([], $this->permissions->undeclaredAbilitiesOf('editor'), 'What\'s revoked wins.');

        // Taking it back is the safe way round
        $sam = self::getContainer()->get(UserWriter::class)->changeRoles($had->id, ['clerk'], []);
        $this->grants()->takeRoleBack($sam, 'clerk', self::PASSWORD);
        self::assertSame(['desk'], $this->fresh($sam)->roles);
    }

    public function testItsTakenBackFromSomeoneSuspendedToo(): void
    {
        $users = self::getContainer()->get(UserWriter::class);
        $this->role('secretary', [self::STRICT]);
        $this->give($this->kim, self::STRICT);
        $users->changeRoles($this->kim->id, ['secretary'], []);
        $users->suspend($this->kim->id);

        $this->grants()->takeBackFrom($this->kim, self::STRICT, self::PASSWORD);
        $this->grants()->takeRoleBack($this->kim, 'secretary', self::PASSWORD);
        self::assertSame(['editor'], $this->fresh($this->kim)->roles);
        self::assertCount(2, array_filter($this->entries('user.strict_roles_changed', $this->kim->id), static fn (AuditEntry $entry): bool => [] !== ($entry->details['removed'] ?? [])));

        $this->refused(StrictGrantException::TARGET, fn () => $this->grants()->giveTo($this->kim, self::STRICT, self::PASSWORD));
        $this->refused(StrictGrantException::TARGET, fn () => $this->grants()->giveRole($this->kim, 'secretary', self::PASSWORD));
    }

    public function testClearingTheSettingsIsAChangeOfAccess(): void
    {
        $role = self::getContainer()->get(PersonalRoles::class)->nameFor(StrictGrants::ABILITY);

        self::assertSame(1, $this->console('quire:settings:clear', ['key' => Permissions::SETTING]));
        self::getContainer()->get(Settings::class)->reset();
        $this->permissions->reset();
        self::assertSame([$role], $this->permissions->rolesWith(StrictGrants::ABILITY));
        self::assertSame(0, $this->console('quire:settings:clear', ['key' => StrictGrants::CONTACT]));
    }

    public function testNothingIsGivenWhenTheContactIsGoneByThen(): void
    {
        self::getContainer()->get(Settings::class)->get(StrictGrants::CONTACT);
        // As another request would, after this one read it
        $this->connection->executeStatement('DELETE FROM quire.setting WHERE name = ?', [StrictGrants::CONTACT]);

        $this->refused(StrictGrantException::NO_CONTACT, fn () => $this->grants()->give(self::STRICT, 'editor', self::PASSWORD));
        self::assertSame([], $this->permissions->rolesWith(self::STRICT));
        self::assertSame([], $this->told());
    }

    public function testChangesOfAccessWaitForEachOther(): void
    {
        $this->role('desk', []);
        /** @var array{driver: 'pdo_pgsql', host: string, port: int, user: string, password: string, dbname: string} $params */
        $params = $this->connection->getParams();
        $other = DriverManager::getConnection($params);
        $other->beginTransaction();
        $users = self::getContainer()->get(UserWriter::class);
        $transfer = self::getContainer()->get(SettingsTransfer::class);
        $import = $transfer->plan([Permissions::ROLES_SETTING => ['desk' => 'Front desk']]);
        $writers = [
            'grant' => fn () => $this->permissions->grant('desk', ['quire.users.manage']),
            'revoke' => fn () => $this->permissions->revoke('editor', ['content.post.publish']),
            'change' => fn () => $this->permissions->changeAbilities('desk', ['quire.users.manage'], []),
            'set' => fn () => $this->permissions->setAbilities('desk', []),
            'reset' => fn () => $this->permissions->restoreDefaults(['content.post.publish']),
            'add a role' => static fn () => self::getContainer()->get(SiteRoles::class)->create('twin', 'Twin'),
            'rename a role' => static fn () => self::getContainer()->get(SiteRoles::class)->relabel('desk', 'Front desk'),
            'delete a role' => static fn () => self::getContainer()->get(SiteRoles::class)->delete('desk'),
            'import' => static fn () => $transfer->apply($import),
            'set a setting' => static fn () => self::getContainer()->get(Actions::class)->run('setting.set', ['setting' => Permissions::ROLES_SETTING, 'value' => ['desk' => 'Front desk', ...self::getContainer()->get(Permissions::class)->siteRoles()]]),
            'clear a setting' => fn (): int => $this->console('quire:settings:clear', ['key' => Permissions::ROLES_SETTING]),
            'add a user' => static fn () => $users->create(new CreateUser('Mo', 'mo@example.net')),
            'change roles' => fn () => $users->changeRoles($this->kim->id, ['member'], []),
            'set roles' => fn () => $users->setRoles($this->kim->id, ['member']),
            'suspend' => fn () => $users->suspend($this->kim->id),
            'delete' => fn () => $users->delete($this->kim->id),
        ];

        try {
            // This test's own transaction holds it, since it changed access above: the other waits, whoever writes
            $this->connection->executeStatement("SET LOCAL lock_timeout = '100ms'");
            self::assertFalse($other->fetchOne("SELECT pg_try_advisory_xact_lock(hashtextextended('quire.access', 0))"));
        } finally {
            $other->rollBack();
        }

        // And each takes it, before any user's row
        foreach ($writers as $writer => $write) {
            $statements = $this->statementsOf($write);
            $lock = array_find_key($statements, static fn (string $sql): bool => str_contains($sql, "'quire.access'"));
            $row = array_find_key($statements, static fn (string $sql): bool => str_contains($sql, 'FOR UPDATE') || 1 === preg_match('/^(?:UPDATE|DELETE FROM|INSERT INTO) quire\.(?:app_user|setting|content)\b/', $sql));
            self::assertNotNull($lock, $writer);
            self::assertTrue(null === $row || $lock < $row, $writer);
        }

        $other->close();
    }

    /**
     * What a change runs on the database, then undone.
     *
     * @return list<string>
     */
    private function statementsOf(\Closure $write): array
    {
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();
        $this->connection->beginTransaction();

        try {
            $write();
        } catch (DriverException $e) {
            self::fail($e->getMessage());
        } finally {
            $this->connection->rollBack();
            self::getContainer()->get(Settings::class)->reset();
            $this->permissions->reset();
        }

        $statements = [];

        foreach ($holder->getData()['default'] ?? [] as $query) {
            $statements[] = \is_string($query['sql'] ?? null) ? ltrim($query['sql']) : '';
        }

        return $statements;
    }

    private function refused(string $reason, \Closure $do): void
    {
        try {
            $do();
            self::fail('Not refused.');
        } catch (StrictGrantException $e) {
            self::assertSame($reason, $e->reason, $e->getMessage());
        }
    }

    /**
     * Made here for its mail transport, and because no page uses it yet.
     */
    private function grants(): StrictGrants
    {
        $container = self::getContainer();
        $mailer = $container->get(UserMailer::class);

        if ($this->mailer instanceof MailerInterface) {
            $postman = new Postman($container->get(Settings::class), $container->get(SiteAddress::class), $container->get('translator'), $container->get('twig'), $container->get('twig.mime_body_renderer'), $this->mailer);
            $mailer = new UserMailer($container->get(Settings::class), $container->get(SiteAddress::class), $container->get(Labels::class), $postman, $container->get(ClockInterface::class));
        }

        return new StrictGrants(
            $this->permissions,
            $container->get(Delegation::class),
            $container->get(PersonalRoles::class),
            $container->get(AccessLock::class),
            $container->get(CurrentUser::class),
            $container->get(UserRepository::class),
            $container->get(UserWriter::class),
            $container->get(Confirmation::class),
            $container->get(Settings::class),
            new MailSetup($mailer, new Transports([$this->mailerDsn])),
            $mailer,
            $container->get(AuditLog::class),
            $this->logger,
        );
    }

    private function give(User $user, string $ability): User
    {
        self::getContainer()->get(PersonalRoles::class)->give($user, $ability);

        return $this->fresh($user);
    }

    /**
     * @param list<string> $abilities
     */
    private function role(string $name, array $abilities): void
    {
        self::getContainer()->get(SiteRoles::class)->create($name, ucfirst($name));
        $this->permissions->grant($name, $abilities);
    }

    /**
     * @param list<string> $roles
     */
    private function user(string $name, array $roles): User
    {
        $name .= ' ';

        return self::getContainer()->get(UserWriter::class)->create(new CreateUser(trim($name), strtolower(trim($name)).'-'.bin2hex(random_bytes(3)).'@example.com', password: self::PASSWORD, roles: $roles));
    }

    private function fresh(User $user): User
    {
        return self::getContainer()->get(UserRepository::class)->find($user->id) ?? self::fail('Gone.');
    }

    private function signIn(User $user): void
    {
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $requests = self::getContainer()->get(RequestStack::class);
        $requests->pop();
        $request = Request::create('/');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requests->push($request);
        // Never enough to give one: that takes the password itself
        self::assertSame(null !== $user->passwordHash, self::getContainer()->get(Confirmation::class)->confirm(self::PASSWORD));
    }

    private function entry(string $action, string $subject): AuditEntry
    {
        return $this->entries($action, $subject)[0] ?? self::fail(\sprintf('No entry "%s" about %s.', $action, $subject));
    }

    /**
     * @return list<AuditEntry>
     */
    private function entries(string $action, string $subject): array
    {
        return array_values(array_filter(self::getContainer()->get(AuditLog::class)->find(new AuditQuery(subjectId: $subject), perPage: 50)->entries, static fn (AuditEntry $entry): bool => $entry->action === $action));
    }

    /**
     * @param array<string, mixed> $details
     * @param list<string>         $order
     *
     * @return array<string, mixed>
     */
    private function sorted(array $details, array $order): array
    {
        return array_replace(array_intersect_key(array_flip($order), $details), $details);
    }

    /**
     * @return list<string|null>
     */
    private function told(): array
    {
        return array_values(array_map(static fn (RawMessage $message): string => $message instanceof Email ? $message->getTo()[0]->getAddress() : '', self::getMailerMessages()));
    }

    /**
     * @param array<string, mixed> $input
     */
    private function console(string $command, array $input): int
    {
        self::assertNotNull(self::$kernel);

        return new CommandTester(new Application(self::$kernel)->find($command))->execute($input, ['interactive' => false]);
    }
}
