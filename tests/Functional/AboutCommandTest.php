<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\Migrations\Version\Direction;
use Doctrine\Migrations\Version\ExecutionResult;
use Doctrine\Migrations\Version\Version;
use Psr\Clock\ClockInterface;
use Quire\Database\MigrationsFactory;
use Quire\Extension\Boot\OfflineBoot;
use Quire\Extension\Exception\ExtensionStateException;
use Quire\Extension\ExtensionManager;
use Quire\Extension\InstalledExtensions;
use Quire\Extension\State\ExtensionStateStoreInterface;
use Quire\Extension\State\PinnedState;
use Quire\Mail\MailSettings;
use Quire\Routing\ShadowedRoutes;
use Quire\Runtime\ServerContract;
use Quire\Runtime\SiteReport;
use Quire\Settings\Settings;
use Quire\Storage\Internal\DiskFactory;
use Quire\Storage\Internal\InstalledDisks;
use Quire\Storage\StorageDisks;
use Quire\Theme\Themes;
use Quire\User\CreateUser;
use Quire\User\Role;
use Quire\User\UserRepository;
use Quire\User\UserWriter;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\UriSigner;

/**
 * "quire:about": what tools that manage sites (Quire Server) read about a site.
 */
final class AboutCommandTest extends KernelTestCase
{
    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testTheReportHasWhatAServerReliesOn(): void
    {
        $report = $this->report();

        self::assertSame(ServerContract::VERSION, $report['contract']);
        self::assertSame(\PHP_VERSION, $report['php']);
        self::assertSame('test', $report['environment']);
        self::assertNotSame('unknown', $report['quire']['version']);
        self::assertSame(0, $report['migrations']['pending']);
        self::assertGreaterThan(0, $report['migrations']['executed']);
        self::assertSame(['executed' => 0, 'pending' => 0], $report['migrations']['site'], 'The app has none of its own.');
        self::assertSame('ok', $report['health']['status']);
        self::assertSame(['cache', 'database', 'extensions'], array_keys($report['health']['checks']));
        self::assertSame([], $report['warnings']);
        self::assertSame([], $report['errors']);
        self::assertNotNull($report['site']['title']);
        self::assertFalse($report['site']['installed'], 'No admin yet.');

        $admin = array_values(array_filter($report['extensions'], static fn (array $extension): bool => 'quire-admin' === $extension['id']));
        self::assertCount(1, $admin);
        self::assertSame(['package' => 'quire/admin', 'type' => 'extension', 'required_by_site' => false], ['package' => $admin[0]['package'], 'type' => $admin[0]['type'], 'required_by_site' => $admin[0]['required_by_site']], 'This site requires no extension of its own.');

        self::getContainer()->get(UserWriter::class)->create(new CreateUser(displayName: 'Ada', email: 'ada@example.com', password: 'correct horse battery', roles: [Role::ADMIN]));
        self::assertTrue($this->report()['site']['installed'], 'Installed once there\'s an admin.');
    }

    public function testTheJsonIsTheReport(): void
    {
        $tester = $this->tester();
        self::assertSame(0, $tester->execute(['--format' => 'json']));

        self::assertSame(
            json_decode(json_encode($this->report(), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR),
            json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    public function testTheTableIsForPeople(): void
    {
        $tester = $this->tester();

        self::assertSame(0, $tester->execute([]));
        $output = $tester->getDisplay();
        self::assertStringContainsString('Server contract', $output);
        self::assertStringContainsString('Healthy.', $output);

        $this->expectExceptionMessageIsOrContains('Unknown format "xml". Use "table" or "json".');
        $tester->execute(['--format' => 'xml']);
    }

    public function testTheReportIsMadeWhenTheDisksCantBeChecked(): void
    {
        // A dormant disk, so the extensions' state is read, and it can't be, e.g. before the site is installed.
        $container = self::getContainer();
        $disks = new StorageDisks([], new DiskFactory($container->get('router'), new UriSigner('test')), new ServiceLocator([]), '/tmp', ['acme-reviews' => ['adapter' => 'local', 'public' => null, 'path' => null]]);
        $state = new class implements ExtensionStateStoreInterface {
            public function enabledIds(): array
            {
                throw new ExtensionStateException('The "quire.extension" table doesn\'t exist yet.');
            }

            public function readOnlyReason(): ?string
            {
                return null;
            }

            public function enable(array $ids): void
            {
            }

            public function disable(array $ids): void
            {
            }
        };
        $container->set(InstalledDisks::class, new InstalledDisks($disks, $container->get(InstalledExtensions::class), $state, $container->get(OfflineBoot::class)));

        $report = $container->get(SiteReport::class)->report();

        self::assertSame(ServerContract::VERSION, $report['contract'], 'What a server relies on is there: e.g. that it can invite the first admin.');
        self::assertSame(['The storage disks couldn\'t be checked (Quire\Extension\Exception\ExtensionStateException): run "bin/console quire:storage:list" to see them.'], $report['warnings']);
        self::assertNull($report['storage'], 'Not known: a tool treats it as such, not as no disks.');
    }

    /**
     * A file in public/ is served before Quire sees the request: one at a page's path (a robots.txt left
     * from before) replaces that page, which the report says.
     */
    public function testTheReportSaysWhenAFileInPublicHidesAPage(): void
    {
        $directory = sys_get_temp_dir().'/quire-public-'.bin2hex(random_bytes(4));
        mkdir($directory);
        touch($directory.'/login');

        try {
            $container = self::getContainer();
            $container->set(ShadowedRoutes::class, new ShadowedRoutes($container->get('router'), $directory));

            self::assertSame(['The file public/login is served instead of the page at /login that Quire or an extension makes. Delete it, unless it\'s meant to replace that page.'], $container->get(SiteReport::class)->report()['warnings']);
        } finally {
            unlink($directory.'/login');
            rmdir($directory);
        }
    }

    public function testTheReportSaysWhenEmailsWouldComeFromLocalhost(): void
    {
        $container = self::getContainer();
        $settings = $container->get(Settings::class);
        $report = static fn (): array => new SiteReport($container->get(InstalledExtensions::class), $container->get(ExtensionManager::class), $container->get(Themes::class), $settings, $container->get(UserRepository::class), $container->get(MigrationsFactory::SERVICE), [], 'test', '', $container->get(InstalledDisks::class), $container->get(Connection::class), $container->get(PinnedState::class), $container->get(ShadowedRoutes::class), $container->get(ClockInterface::class))->report()['warnings'];

        self::assertCount(1, array_filter($report(), static fn (string $warning): bool => str_contains($warning, 'noreply@localhost')), 'No address and no sender.');

        $settings->set(MailSettings::FROM, 'News <news@example.test>');

        try {
            self::assertSame([], array_filter($report(), static fn (string $warning): bool => str_contains($warning, 'noreply@localhost')), 'A sender is enough.');
        } finally {
            $settings->restoreDefault(MailSettings::FROM);
        }
    }

    public function testTheReportSaysWhereTheStoredFilesAre(): void
    {
        $storage = $this->report()['storage'];

        self::assertNotNull($storage);
        self::assertNotSame([], $storage, 'The test site has disks (its fixture extension\'s).');
        self::assertSame(['local'], array_values(array_unique(array_column($storage, 'adapter'))));
        self::assertStringStartsWith('local: ', (string) $storage[0]['location']);
    }

    public function testAnUnusedDiskIsReportedWithItsAdapter(): void
    {
        // A disk the site placed on S3 that no enabled extension declares: its adapter, though unused
        $container = self::getContainer();
        $disks = new StorageDisks([], new DiskFactory($container->get('router'), new UriSigner('test')), new ServiceLocator([]), '/tmp', ['acme-photos' => ['adapter' => 's3', 'public' => null, 'bucket' => 'photos']]);
        $state = new class implements ExtensionStateStoreInterface {
            public function enabledIds(): array
            {
                return [];
            }

            public function readOnlyReason(): ?string
            {
                return null;
            }

            public function enable(array $ids): void
            {
            }

            public function disable(array $ids): void
            {
            }
        };
        $container->set(InstalledDisks::class, new InstalledDisks($disks, $container->get(InstalledExtensions::class), $state, $container->get(OfflineBoot::class)));

        $dormant = array_values(array_filter($container->get(SiteReport::class)->report()['storage'] ?? [], static fn (array $disk): bool => 'acme-photos' === $disk['name']));
        self::assertSame([['name' => 'acme-photos', 'adapter' => 's3', 'public' => null, 'location' => null, 'in_use' => false]], $dormant);
    }

    public function testTheSitesOwnMigrationsAreCountedApartFromQuires(): void
    {
        $quire = $this->report()['migrations']['executed'];
        $migrations = self::getContainer()->get('doctrine.migrations.dependency_factory');
        $storage = $migrations->getMetadataStorage();
        $storage->ensureInitialized();
        $storage->complete(new ExecutionResult(new Version('DoctrineMigrations\\Version20261203180000'), Direction::UP, new \DateTimeImmutable('2026-12-03 18:00:00')));

        $report = $this->report();
        self::assertSame(1, $report['migrations']['site']['executed'] ?? null, 'The one the site ran.');
        self::assertSame($quire, $report['migrations']['executed'], 'Quire\'s own count only Quire\'s.');
    }

    public function testErrorsFailTheCommandForPeopleButNotTheReportForTools(): void
    {
        // A content type made in the admin, on a pinned site (tests run pinned): not built
        $revision = $this->connection->fetchOne("INSERT INTO quire.schema_revision (status, documents, steps, created_at) VALUES ('applied', '[{\"name\": \"event\"}]', '[]', now()) RETURNING id");
        $this->connection->executeStatement('INSERT INTO quire.schema_head (singleton, revision_id) VALUES (true, ?)', [$revision]);

        $tester = $this->tester();
        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('content type made in the admin isn\'t built', preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');
        self::assertStringContainsString('Healthy.', $tester->getDisplay(), 'It still serves.');

        self::assertSame(0, $tester->execute(['--format' => 'json']), 'A tool takes a failing exit as no report.');
        $report = json_decode($tester->getDisplay(), true);
        self::assertIsArray($report);
        self::assertCount(1, \is_array($report['errors'] ?? null) ? $report['errors'] : []);
    }

    /**
     * @return array{contract: int, quire: array{version: string, reference: ?string}, php: string, symfony: string, environment: string, site: array{title: ?string, locale: ?string, timezone: ?string, url: ?string, installed: ?bool}, extensions: list<array{id: string, package: string, version: string, type: string, status: string, required_by_site: bool}>, theme: ?string, storage: list<array{name: string, adapter: string, public: ?bool, location: ?string, in_use: bool}>|null, migrations: array{executed: ?int, pending: ?int, site: array{executed: ?int, pending: ?int}|null}, health: array{status: string, checks: array<string, array{status: string, message?: string}>}, warnings: list<string>, errors: list<string>}
     */
    private function report(): array
    {
        return self::getContainer()->get(SiteReport::class)->report();
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new Application(self::$kernel ?? throw new \LogicException('No kernel.'))->find('quire:about'));
    }
}
