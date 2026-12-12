<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\RecordingAppRebuilder;
use App\Tests\Support\ScratchDatabases;
use Doctrine\DBAL\Connection;
use Quire\Backup\BackupContents;
use Quire\Backup\BackupLog;
use Quire\Backup\BackupRun;
use Quire\Backup\Backups;
use Quire\Backup\Internal\PostgresTools;
use Quire\Backup\Internal\RestoreChecks;
use Quire\Content\Command\CreateContent;
use Quire\Content\ContentWriter;
use Quire\Extension\Boot\OfflineBoot;
use Quire\Extension\InstalledExtensions;
use Quire\Extension\Rebuild\AppRebuilderInterface;
use Quire\Extension\State\ExtensionStateStoreInterface;
use Quire\Extension\State\SiteRequiredStateStore;
use Quire\Storage\Internal\InstalledDisks;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * quire:backup and quire:restore. The site from backup to restore is in {@see \App\Tests\Acceptance\ContentCoreTest}.
 */
final class BackupsTest extends WebTestCase
{
    use ScratchDatabases;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/quire-backups-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $files = glob($this->directory.'/*');
        array_map(unlink(...), false === $files ? [] : $files);
        rmdir($this->directory);
        parent::tearDown();
    }

    public function testABackupFileAppearsOnlyWhenCompleteAndOnlyItsOwnerCanReadIt(): void
    {
        $this->clientForNewDatabase('backup');
        $file = $this->directory.'/site.dump';

        $output = $this->console('quire:backup', ['file' => $file]);

        self::assertStringContainsString('Backed up to '.$file, $output);
        self::assertSame(0o600, fileperms($file) & 0o777);
        self::assertSame([$file], glob($this->directory.'/*'));
        self::assertStringContainsString('already exists', $this->console('quire:backup', ['file' => $file], expectedStatus: 1));

        // When the site was last backed up, e.g. for its health on the admin's Home.
        $last = self::getContainer()->get(BackupLog::class)->last();
        self::assertNotNull($last);
        self::assertSame([true, filesize($file), $file, null], [$last->ok, $last->bytes, $last->target, $last->problem], 'A refused backup isn\'t one.');
        self::assertEqualsWithDelta(time(), $last->finishedAt->getTimestamp(), 60);
        self::assertEquals($last, self::getContainer()->get(BackupLog::class)->lastSuccessful());
    }

    public function testTheLastBackupIsTheLastRecordedEvenWhenTheClockSteppedBack(): void
    {
        $this->clientForNewDatabase('backup_log');
        $log = self::getContainer()->get(BackupLog::class);
        $now = new \DateTimeImmutable('2026-11-09 13:02:05');

        $log->record(new BackupRun($now, true, target: '/backups/good.tar'));
        // The clock was corrected back a second in between, as NTP or a virtual machine's host does.
        $log->record(new BackupRun($now->modify('-1 second'), false, target: '/backups/failed.tar', problem: 'Incomplete'));

        self::assertSame('/backups/failed.tar', $log->last()?->target, 'It failed: that mustn\'t be hidden by the time it says.');
        self::assertSame('/backups/good.tar', $log->lastSuccessful()?->target);

        for ($i = 1; $i <= 100; ++$i) {
            $log->record(new BackupRun($now->modify(\sprintf('-%d hours', $i)), true, target: \sprintf('/backups/%d.tar', $i)));
        }

        $kept = self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT target FROM quire.backup_run ORDER BY id');
        self::assertCount(100, $kept);
        self::assertSame(['/backups/1.tar', '/backups/100.tar'], [$kept[0], $kept[99]], 'The oldest recorded go, not the ones with the earliest times.');
    }

    public function testAFailedRestorePutsTheDataFromBeforeBack(): void
    {
        $this->clientForNewDatabase('rollback');
        $rebuilder = new RecordingAppRebuilder(failWith: 'A migration failed.');
        self::getContainer()->set(AppRebuilderInterface::class, $rebuilder);
        $file = $this->backupWith('In the backup');
        $this->writeContent('Added later');

        $output = $this->console('quire:restore', ['file' => $file, '--force' => true], expectedStatus: 1);

        self::assertStringContainsString('the data from before is back in place. A migration failed.', $output);
        self::assertSame(['In the backup', 'Added later'], $this->titles());
        self::assertSame([true, false], $rebuilder->calls, 'The application is rebuilt for the data from before.');
        self::assertFalse(self::getContainer()->get(RestoreChecks::class)->schemaExists(RestoreChecks::REPLACED_SCHEMA));
    }

    public function testRestoringReplacesQuiresDataAndLeavesTheApplicationsAlone(): void
    {
        $this->clientForNewDatabase('shared');
        self::getContainer()->set(AppRebuilderInterface::class, new RecordingAppRebuilder());
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('CREATE TABLE public.tournament (name TEXT)');
        $connection->executeStatement("INSERT INTO public.tournament VALUES ('Spring Cup')");
        $file = $this->backupWith('In the backup');
        $this->writeContent('Added later');
        $connection->executeStatement("INSERT INTO public.tournament VALUES ('Summer Cup')");

        $this->console('quire:restore', ['file' => $file], expectedStatus: 1);
        self::assertSame(['In the backup', 'Added later'], $this->titles(), 'Existing data is only replaced with --force.');

        $this->console('quire:restore', ['file' => $file, '--force' => true]);

        self::assertSame(['In the backup'], $this->titles());
        self::assertSame(['Spring Cup', 'Summer Cup'], $connection->fetchFirstColumn('SELECT name FROM public.tournament ORDER BY name'), 'The application\'s data is neither backed up nor replaced.');
        self::assertSame(
            $this->countRows("SELECT count(*) FROM pg_tables WHERE schemaname = 'quire'"),
            self::getContainer()->get(Backups::class)->inspect($file)->tables,
            'Quire\'s and the fixture extension\'s tables only, not the application\'s.',
        );
    }

    public function testARestoreBringsBackNoJobsSoNoEmailGoesOutAgain(): void
    {
        $this->clientForNewDatabase('jobs');
        self::getContainer()->set(AppRebuilderInterface::class, new RecordingAppRebuilder());
        $connection = self::getContainer()->get(Connection::class);
        // A reset link waiting to go out, and one that failed after its retries.
        foreach (['default' => 'waiting https://example.test/reset/abc', 'failed' => 'failed https://example.test/reset/def'] as $queue => $body) {
            $connection->executeStatement('INSERT INTO quire.job (body, headers, queue_name, created_at, available_at) VALUES (?, ?, ?, now(), now())', [$body, '[]', $queue]);
        }

        $file = $this->backupWith('In the backup');
        new \PharData($file)->extractTo($this->directory.'/extracted', 'database.dump');
        $contents = self::getContainer()->get(PostgresTools::class)->run('pg_restore', ['--list', $this->directory.'/extracted/database.dump']);
        unlink($this->directory.'/extracted/database.dump');
        rmdir($this->directory.'/extracted');
        self::assertMatchesRegularExpression('/ TABLE quire job /', $contents, 'The queue\'s table is in the backup');
        self::assertDoesNotMatchRegularExpression('/ TABLE DATA quire job /', $contents, 'but not its rows: links waiting to go out aren\'t in backups.');
        self::assertMatchesRegularExpression('/ TABLE DATA quire content /', $contents);

        $this->console('quire:restore', ['file' => $file, '--force' => true]);

        self::assertSame(['In the backup'], $this->titles());
        self::assertEquals(0, $connection->fetchOne('SELECT count(*) FROM quire.job'), 'Nothing the backup was made with runs again: the queue is there, empty.');
    }

    public function testRestoringIsRefusedWhenTheApplicationDependsOnQuiresTables(): void
    {
        $this->clientForNewDatabase('dependent');
        $file = $this->backupWith('In the backup');
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('CREATE TABLE public.tournament (page_id UUID REFERENCES quire.content (id))');

        $output = $this->console('quire:restore', ['file' => $file, '--force' => true], expectedStatus: 1);

        self::assertStringContainsString('the foreign key tournament_page_id_fkey on tournament', $output);
    }

    public function testABackupDescribesTheCodeItNeeds(): void
    {
        $this->clientForNewDatabase('describe');
        $backup = self::getContainer()->get(Backups::class)->inspect($this->backupWith('In the backup'));

        self::assertContains(\Quire\Migrations\Version20261021120000::class, $backup->migrations);
        self::assertContains(\Quire\Fixtures\Hello\Migrations\Version20261022150000::class, $backup->migrations);
        self::assertSame([], $backup->enabledExtensions, 'The test configuration pins the extensions, so the database lists none.');
        self::assertSame([], self::getContainer()->get(Backups::class)->problems($backup));

        $output = $this->console('quire:restore', ['file' => $this->directory.'/in-the-backup.dump', '--dry-run' => true]);
        self::assertStringContainsString(\sprintf('Migrations %d', \count($backup->migrations)), $output);
        self::assertCount($this->countRows('SELECT count(*) FROM quire.migration_versions'), $backup->migrations);
        self::assertStringContainsString('It would replace the current data (1 content item).', $output);
    }

    public function testTheRestorePreviewNamesContentTypesMadeInTheAdminThatWontBeBuilt(): void
    {
        $this->clientForNewDatabase('schema');
        $connection = self::getContainer()->get(Connection::class);
        $documents = [
            ['quire-schema' => 1, 'kind' => 'content-type', 'id' => '00000000-0000-4000-8000-000000000001', 'name' => 'event', 'label' => 'Event', 'plural' => 'Events', 'fields' => []],
            // Adds a field to a type of an extension that's gone
            ['quire-schema' => 1, 'kind' => 'content-type', 'id' => '00000000-0000-4000-8000-000000000002', 'name' => 'talk', 'existing' => true, 'fields' => [
                ['id' => '00000000-0000-4000-8000-000000000003', 'name' => 'room', 'type' => 'string', 'label' => 'Room', 'help' => null, 'required' => false, 'options' => []],
            ]],
        ];
        $old = $connection->fetchOne("INSERT INTO quire.schema_revision (status, documents, steps, created_at) VALUES ('superseded', '[]', '[]', now()) RETURNING id");
        $head = $connection->fetchOne("INSERT INTO quire.schema_revision (base_id, status, documents, steps, created_at) VALUES (?, 'applied', CAST(? AS jsonb), '[]', now()) RETURNING id", [$old, json_encode($documents)]);
        $connection->executeStatement('INSERT INTO quire.schema_head (singleton, revision_id) VALUES (TRUE, ?)', [$head]);

        $backup = self::getContainer()->get(Backups::class)->inspect($this->backupWith('With a schema'));

        self::assertEquals($documents, $backup->schemaDocuments, 'The head\'s, not an older revision\'s.');
        $leftOut = self::getContainer()->get(Backups::class)->leftOut($backup);
        self::assertCount(1, $leftOut);
        self::assertStringContainsString('"talk"', $leftOut[0]);

        $output = $this->console('quire:restore', ['file' => $this->directory.'/with-a-schema.dump', '--dry-run' => true]);
        self::assertStringContainsString('these content types made in the admin won\'t be built', $output);
        self::assertStringContainsString('The backup can be restored.', $output, 'A warning, not a refusal.');
        self::assertSame([], self::getContainer()->get(Backups::class)->leftOut($this->contents()), 'Nothing made in the admin.');
    }

    public function testBackupsOfNewerCodeAreRefused(): void
    {
        self::bootKernel();
        $backup = $this->contents(migrations: [
            \Quire\Migrations\Version20261021120000::class,
            'Quire\Migrations\Version29990101000000',
            'Quire\Fixtures\Hello\Migrations\Version29990101000000',
            'Acme\Gone\Migrations\Version20261021120000',
        ]);

        self::assertSame([
            'The backup was made with a newer version of Quire: it has migrations this code doesn\'t have (Version29990101000000). Update Quire first.',
            'The backup was made with a newer version of the extension "quire-fixture-hello": it has migrations this code doesn\'t have (Version29990101000000). Update the extension "quire-fixture-hello" first.',
        ], self::getContainer()->get(RestoreChecks::class)->problems($backup), 'Migrations of extensions that aren\'t enabled, like "Acme\Gone", don\'t matter.');
    }

    public function testBackupsWithExtensionsThatArentInstalledAreRefused(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $checks = $this->checks($container->get(OfflineBoot::class));

        self::assertSame([], $checks->problems($this->contents(extensions: ['quire-fixture-hello'])), 'An installed extension the backup has enabled is fine.');
        self::assertSame(
            ['The backup has the extension "acme-gone" enabled, which isn\'t installed here. Install it with Composer first.'],
            $checks->problems($this->contents(extensions: ['acme-gone', 'quire-fixture-hello'])),
        );
    }

    /**
     * The site's required extensions aren't in its database, so not in its backup's list either.
     */
    public function testTheExtensionsTheSiteRequiresRunWithTheBackups(): void
    {
        self::bootKernel();
        $installed = self::getContainer()->get(InstalledExtensions::class);
        file_put_contents($this->directory.'/extend.php', <<<'PHP'
            <?php

            use Quire\Extend;

            return [
                new Extend\ContentType('publication')
                    ->label('Publication', 'Publications')
                    ->field('pdf', 'quire-media.file', options: ['accept' => ['pdf']]),
            ];
            PHP);
        $boot = new OfflineBoot($installed, $this->directory, 'test');
        $backup = $this->contents(extensions: ['quire-seo']);

        self::assertSame([], $this->checks($boot, ['quire-admin', 'quire-media'])->problems($backup), 'As the site itself runs.');
        self::assertStringContainsString('Unknown type "quire-media.file"', implode("\n", $this->checks($boot)->problems($backup)), 'A site that doesn\'t require it can\'t load its types.');

        $newer = $this->contents(migrations: ['Quire\Media\Migrations\Version29990101000000'], extensions: ['quire-seo']);
        self::assertSame(
            ['The backup was made with a newer version of the extension "quire-media": it has migrations this code doesn\'t have (Version29990101000000). Update the extension "quire-media" first.'],
            $this->checks($boot, ['quire-admin', 'quire-media'])->problems($newer),
            'Their migrations are checked too.',
        );
    }

    public function testFilesThatArentBackupsOfQuireAreRefused(): void
    {
        $this->clientForNewDatabase('foreign');
        file_put_contents($this->directory.'/notes.txt', 'Not a backup');

        self::assertStringContainsString('isn\'t a backup made by quire:backup', $this->console('quire:restore', ['file' => $this->directory.'/notes.txt'], expectedStatus: 1));
        self::assertStringContainsString('Can\'t read', $this->console('quire:restore', ['file' => $this->directory.'/missing.dump'], expectedStatus: 1));
    }

    private function backupWith(string $title): string
    {
        $this->writeContent($title);
        $file = \sprintf('%s/%s.dump', $this->directory, strtolower(str_replace(' ', '-', $title)));
        self::getContainer()->get(Backups::class)->create($file);

        return $file;
    }

    private function writeContent(string $title): void
    {
        self::getContainer()->get(ContentWriter::class)->create(new CreateContent('post', $title));
    }

    /**
     * @return list<string>
     */
    private function titles(): array
    {
        /** @var list<string> $titles */
        $titles = self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT title FROM quire.content ORDER BY id');

        return $titles;
    }

    /**
     * @param list<string> $migrations
     * @param list<string> $extensions
     * @param list<mixed>  $schemaDocuments
     */
    private function contents(array $migrations = [], array $extensions = [], array $schemaDocuments = []): BackupContents
    {
        return new BackupContents(null, 'app', '18.0', 8, $migrations, $extensions, schemaDocuments: $schemaDocuments);
    }

    /**
     * The checks of a site whose extensions aren't pinned, as the tests' are.
     *
     * @param list<string> $required The extensions the site requires
     */
    private function checks(OfflineBoot $boot, array $required = []): RestoreChecks
    {
        $container = self::getContainer();

        return new RestoreChecks(
            $container->get(Connection::class),
            $container->get(InstalledExtensions::class),
            new SiteRequiredStateStore(new class implements ExtensionStateStoreInterface {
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
            }, $required),
            $container->get(InstalledDisks::class),
            $boot,
            $required,
        );
    }

    private function countRows(string $sql): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne($sql);
        \assert(is_numeric($count));

        return (int) $count;
    }
}
