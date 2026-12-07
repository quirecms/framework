<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\RecordingAppRebuilder;
use App\Tests\Support\ScratchDatabases;
use Doctrine\DBAL\Connection;
use Quire\Backup\Backups;
use Quire\Extension\Rebuild\AppRebuilderInterface;
use Quire\Schema\Job\ApplySchemaSteps;
use Quire\Testing\JobRunner;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A backup made while a schema change moves its data holds no job queue: once restored, the change
 * resumes on its own after the migrations and finishes.
 */
final class SchemaStepsRestoreTest extends WebTestCase
{
    use ScratchDatabases;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/quire-schema-steps-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
        $this->clientForNewDatabase('steps');
        self::getContainer()->set(AppRebuilderInterface::class, new RecordingAppRebuilder());
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    public function testAChangeRestoredMidwayResumesAfterTheMigrationsAndFinishes(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        // "venue" renamed to "place": one value has moved, one hasn't, and the job is waiting
        $revision = $connection->fetchOne(
            "INSERT INTO quire.schema_revision (status, documents, steps, created_at, applied_at) VALUES ('applied', CAST(? AS jsonb), CAST(? AS jsonb), now(), now()) RETURNING id",
            [
                json_encode([['quire-schema' => 1, 'kind' => 'content-type', 'id' => '00000000-0000-4000-8000-000000000001', 'name' => 'event', 'label' => 'Event', 'plural' => 'Events', 'fields' => [
                    ['id' => '00000000-0000-4000-8000-000000000002', 'name' => 'place', 'formerly' => ['venue'], 'type' => 'string', 'label' => 'Place', 'help' => null, 'required' => false, 'options' => []],
                ]]]),
                json_encode([['action' => 'rename', 'kind' => 'content-type', 'document' => 'event', 'field' => '00000000-0000-4000-8000-000000000002', 'from' => ['venue'], 'to' => 'place', 'phase' => 'data', 'changed' => 1]]),
            ],
        );
        $connection->executeStatement('INSERT INTO quire.schema_head (singleton, revision_id) VALUES (TRUE, ?)', [$revision]);
        $moved = $this->item($connection, ['place' => 'Hall']);
        $unmoved = $this->item($connection, ['venue' => 'Room']);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ApplySchemaSteps());

        $this->backups()->create($this->directory.'/site.tar');
        $this->backups()->restore($this->directory.'/site.tar', static function (string $output): void {});

        self::assertSame(0, $this->waiting($connection), 'The backup held no job.');

        $this->migrate();

        self::assertSame(1, $this->waiting($connection), 'Sent again after the migrations.');
        JobRunner::run(self::getContainer(), 10);

        self::assertSame('{"place": "Hall"}', $connection->fetchOne('SELECT fields::text FROM quire.content WHERE id = ?', [$moved]));
        self::assertSame('{"place": "Room"}', $connection->fetchOne('SELECT fields::text FROM quire.content WHERE id = ?', [$unmoved]));
        self::assertSame('done', $connection->fetchOne("SELECT steps -> 0 ->> 'phase' FROM quire.schema_revision WHERE id = ?", [$revision]));
        self::assertNotSame($revision, $connection->fetchOne('SELECT revision_id FROM quire.schema_head'), 'Finished by a revision without the former name.');

        $this->migrate();
        self::assertSame(0, $this->waiting($connection), 'Nothing left to resume.');
    }

    private function backups(): Backups
    {
        return self::getContainer()->get(Backups::class);
    }

    /**
     * Runs the migrations as the console does, terminate listeners included.
     */
    private function migrate(): void
    {
        $application = new Application(self::$kernel ?? throw new \LogicException('Boot a kernel first.'));
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $status = $tester->run(['command' => 'quire:migrations:migrate', '--no-interaction' => true, '--allow-no-migration' => true]);
        self::assertSame(0, $status, $tester->getDisplay());
    }

    private function waiting(Connection $connection): int
    {
        $count = $connection->fetchOne("SELECT count(*) FROM quire.job WHERE body LIKE '%ApplySchemaSteps%'");

        return is_numeric($count) ? (int) $count : -1;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function item(Connection $connection, array $fields): string
    {
        $slug = 'event-'.bin2hex(random_bytes(4));
        $id = $connection->fetchOne(
            "INSERT INTO quire.content (type, status, locale, title, slug, path, body_format, fields, created_at, updated_at) VALUES ('event', 'draft', 'en', 'Event', ?, ?, 'markdown', CAST(? AS jsonb), now(), now()) RETURNING id",
            [$slug, '/'.$slug, json_encode((object) $fields)],
        );
        \assert(\is_string($id));

        return $id;
    }
}
