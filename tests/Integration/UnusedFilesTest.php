<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\DBAL\Connection;
use Quire\Content\Command\CreateContent;
use Quire\Content\Command\UpdateContent;
use Quire\Content\ContentWriter;
use Quire\Settings\Settings;
use Quire\Storage\Internal\GarbageCollector;
use Quire\Storage\ObjectStore;
use Quire\Storage\StoredObject;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A stored file is kept for the grace period after it's found unused, however long ago it was stored.
 */
final class UnusedFilesTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private Connection $connection;

    private ObjectStore $objects;

    private MockClock $clock;

    protected function setUp(): void
    {
        // On the second: a file's time is stored to the second, and these tests are about exact periods
        $clock = self::mockTime(new \DateTimeImmutable('-60 days 12:00'));
        self::assertInstanceOf(MockClock::class, $clock);
        $this->clock = $clock;
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->objects = self::getContainer()->get(ObjectStore::class);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testTheCountStartsWhenAFileIsFoundUnused(): void
    {
        $file = $this->file();
        $this->attach($file);
        $this->clock->modify('+50 days');
        self::assertSame(0, $this->collect()['kept'], 'An extension\'s foreign key is a use.');
        self::assertNull($this->unusedSince($file));

        $this->release($file);
        self::assertSame([0, 1], [$this->collect()['objects'], $this->collect()['kept']]);
        $this->clock->modify('+3 days -1 second');
        $this->collect();
        self::assertTrue($this->exists($file), 'A second short of the grace period.');

        $this->clock->modify('+1 second');
        self::assertSame(1, $this->collect()['objects']);
        self::assertFalse($this->exists($file));
    }

    public function testAFileUsedAtARunStartsOver(): void
    {
        $file = $this->file();
        $this->collect();
        $this->clock->modify('+2 days');
        $this->attach($file);
        $this->collect();
        self::assertNull($this->unusedSince($file));

        $this->release($file);
        $this->clock->modify('+2 days');
        $this->collect();
        self::assertTrue($this->exists($file), 'Counted from now, not from four days ago.');
    }

    public function testStoringItAgainBetweenRunsStartsOver(): void
    {
        $file = $this->file('The same text.');
        $this->collect();
        self::assertNotNull($this->unusedSince($file));

        $this->clock->modify('+4 days');
        self::assertSame($file->id, $this->file('The same text.')->id);
        self::assertNull($this->unusedSince($file), 'At once, not at the next run.');
        $this->clock->modify('+1 hour');
        $this->collect();

        self::assertTrue($this->exists($file));
    }

    public function testContentUsingItBetweenRunsStartsOver(): void
    {
        self::getContainer()->get(Settings::class)->set('quire.content.revisions_keep', 1);
        $writer = self::getContainer()->get(ContentWriter::class);
        $file = $this->file();
        $this->collect();
        $this->clock->modify('+4 days');

        $post = $writer->create(new CreateContent('post', 'Hello', fields: ['picture' => ['id' => $file->id]]));
        $writer->update(new UpdateContent($post->id, $post->version)->field('picture', null));
        self::assertSame(0, $this->collect()['objects'], 'Used and released since the last run: released a moment ago.');
        self::assertTrue($this->exists($file));

        $this->clock->modify('+3 days');
        $this->collect();
        self::assertFalse($this->exists($file));
    }

    public function testAnUploadInProgressIsntDeletedHoweverShortTheGracePeriod(): void
    {
        $file = $this->file();
        $this->connection->executeStatement('UPDATE quire.storage_object SET unused_since = ? WHERE id = ?', ['2020-01-01 00:00:00+00', $file->id]);

        self::assertSame(0, $this->collect()['objects'], 'Stored a moment ago.');
    }

    public function testADryRunChangesNothingAndSaysWhatIsntCountedYet(): void
    {
        $counted = $this->file();
        $this->collect();
        $this->clock->modify('+3 days +1 second'); // stored before the period too, not just on its first second
        $found = $this->file();

        $output = $this->console(['--dry-run' => true, '--grace' => '3 days']);
        self::assertStringContainsString('Would delete quire-fixture-hello:'.$counted->key, $output);
        self::assertStringContainsString('Unused, but not counted yet: quire-fixture-hello:'.$found->key, $output);
        self::assertStringContainsString('1 more unused object(s) are kept for now', $output);
        self::assertTrue($this->exists($counted));
        self::assertNull($this->unusedSince($found));
    }

    public function testAFirstRunByHandSaysWhyItDeletesNothing(): void
    {
        $file = $this->file();
        $this->clock->modify('+50 days');

        $output = $this->console(['--grace' => '1 day']);
        self::assertStringContainsString('Deleted 0 unused object(s)', $output);
        self::assertStringContainsString('the grace period counts from the first run that finds an object unused', (string) preg_replace('/\s+!?\s*/', ' ', $output));
        self::assertNotNull($this->unusedSince($file));

        self::assertStringContainsString('Deleted 1 unused object(s)', $this->console(['--grace' => '0 days']), 'Without one, at once.');
        self::assertFalse($this->exists($file));
    }

    private function file(?string $content = null): StoredObject
    {
        return $this->objects->store('quire-fixture-hello', $content ?? 'A file '.bin2hex(random_bytes(8)), 'text/plain');
    }

    private function attach(StoredObject $file): void
    {
        $this->connection->insert('quire.quire_fixture_hello_attachment', ['object_id' => $file->id, 'name' => 'a file']);
    }

    private function release(StoredObject $file): void
    {
        $this->connection->delete('quire.quire_fixture_hello_attachment', ['object_id' => $file->id]);
    }

    /**
     * @return array{objects: int, files: int, kept: int}
     */
    private function collect(): array
    {
        return self::getContainer()->get(GarbageCollector::class)->collect($this->clock->now()->modify('-3 days'));
    }

    private function exists(StoredObject $file): bool
    {
        return $this->objects->find($file->id) instanceof StoredObject;
    }

    private function unusedSince(StoredObject $file): ?string
    {
        $since = $this->connection->fetchOne('SELECT unused_since FROM quire.storage_object WHERE id = ?', [$file->id]);

        return \is_string($since) ? $since : null;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function console(array $input): string
    {
        $tester = new CommandTester(new Application(self::$kernel ?? throw new \LogicException())->find('quire:storage:gc'));
        self::assertSame(0, $tester->execute($input), $tester->getDisplay());

        return $tester->getDisplay();
    }
}
