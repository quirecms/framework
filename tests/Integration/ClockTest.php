<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\DBAL\Connection;
use Quire\Audit\AuditLog;
use Quire\Audit\AuditQuery;
use Quire\Clock\Internal\ShiftedClock;
use Quire\Content\Command\CreateContent;
use Quire\Content\Command\UpdateContent;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\ContentWriter;
use Quire\Content\Revision\RevisionRepository;
use Quire\Content\Status;
use Quire\Jobs\JobStatus;
use Quire\User\CreateUser;
use Quire\User\Token\UserTokens;
use Quire\User\UserWriter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Quire reads the time from its clock only: set the clock, and what is stored, shown and compared follows
 * it, in PHP and in the database alike.
 */
final class ClockTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testWhatIsWrittenHasTheClocksTime(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-06-15 12:00:00+02:00'));
        $post = $this->writer()->create(new CreateContent('post', 'Hello'));
        $ada = self::getContainer()->get(UserWriter::class)->create(new CreateUser('Ada', 'ada@example.com'));

        self::assertSame('2026-06-15T10:00:00+00:00', $post->createdAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));
        self::assertSame('2026-06-15T10:00:00+00:00', $ada->createdAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));
    }

    public function testAChangeItsRevisionAndItsAuditEntryHaveOneTime(): void
    {
        $clock = self::mockTime(new \DateTimeImmutable('2026-06-15 12:00:00.400000+00:00'));
        $post = $this->writer()->create(new CreateContent('post', 'Hello'));
        \assert($clock instanceof MockClock);
        $clock->sleep(0.3);
        $after = $this->writer()->update(new UpdateContent($post->id, $post->version)->title('Hello again'));

        $revision = self::getContainer()->get(RevisionRepository::class)->atVersion($post->id, $after->version);
        $entry = self::getContainer()->get(AuditLog::class)->find(new AuditQuery(subjectId: $post->id, action: 'content.updated'))->entries[0] ?? null;

        self::assertNotNull($revision);
        self::assertNotNull($entry);
        self::assertEquals($after->updatedAt, $revision->createdAt);
        self::assertEquals($after->updatedAt, $entry->occurredAt);
    }

    public function testARepeatWithinTheWindowAddsToTheEntryAtTheClocksTime(): void
    {
        $clock = self::mockTime(new \DateTimeImmutable('2026-06-15 12:00:00+00:00'));
        \assert($clock instanceof MockClock);
        $log = self::getContainer()->get(AuditLog::class);

        $first = $log->record('test.saved', 'test', 'a', coalesce: true);
        $clock->sleep(60 * (AuditLog::COALESCE_MINUTES - 1));
        $repeat = $log->record('test.saved', 'test', 'a', coalesce: true);
        $clock->sleep(60 * (AuditLog::COALESCE_MINUTES + 1));
        $later = $log->record('test.saved', 'test', 'a', coalesce: true);

        self::assertNotNull($first);
        self::assertNotNull($repeat);
        self::assertNotNull($later);
        self::assertSame($first->id, $repeat->id, 'Within the window: the same entry.');
        self::assertEquals(new \DateTimeImmutable('2026-06-15 12:14:00+00:00'), $repeat->lastAt);
        self::assertNotSame($first->id, $later->id, 'After it: a new one.');
        self::assertEquals(new \DateTimeImmutable('2026-06-15 12:30:00+00:00'), $later->occurredAt);
    }

    public function testScheduledItemsGoLiveWhenTheClockPassesTheirTime(): void
    {
        $clock = self::mockTime(new \DateTimeImmutable('2026-06-15 12:00:00+00:00'));
        \assert($clock instanceof MockClock);
        $post = $this->writer()->create(new CreateContent('post', 'Later'));
        $this->writer()->transition($post->id, $post->version, Status::SCHEDULE, new \DateTimeImmutable('2026-06-15 12:30:00+00:00'));
        $visible = static fn (): bool => null !== self::getContainer()->get(ContentRepository::class)->query('post')->where('id', '=', $post->id)->first();

        self::assertSame([], $this->writer()->publishDue());
        self::assertFalse($visible(), 'Visitors don\'t see it before its time.');

        $clock->sleep(31 * 60);

        self::assertTrue($visible(), 'They do once the clock passes it, before the job runs.');
        self::assertSame([$post->id], array_map(static fn (Content $item): string => $item->id, $this->writer()->publishDue()));
    }

    public function testTokensLastAsLongAsTheClockSays(): void
    {
        $clock = self::mockTime(new \DateTimeImmutable('2026-06-15 12:00:00+00:00'));
        \assert($clock instanceof MockClock);
        $ada = self::getContainer()->get(UserWriter::class)->create(new CreateUser('Ada', 'ada@example.com'));
        $tokens = self::getContainer()->get(UserTokens::class);
        $token = $tokens->issue($ada, UserTokens::PASSWORD_RESET, new \DateInterval('PT1H'));

        self::assertTrue($tokens->issuedSince($ada, UserTokens::PASSWORD_RESET, $clock->now()->modify('-2 minutes')));
        $clock->sleep(59 * 60);
        self::assertSame($ada->id, $tokens->check($token, UserTokens::PASSWORD_RESET)?->id);
        self::assertFalse($tokens->issuedSince($ada, UserTokens::PASSWORD_RESET, $clock->now()->modify('-2 minutes')));
        $clock->sleep(2 * 60);
        self::assertNull($tokens->check($token, UserTokens::PASSWORD_RESET), 'Expired by the clock.');
    }

    public function testQueuedJobsAreTimedAsTheTransportTimesThemWhateverTheClockSays(): void
    {
        // Messenger's Doctrine transport stamps jobs with the system's time, not the clock's.
        $this->connection->executeStatement(
            "INSERT INTO quire.job (body, headers, queue_name, created_at, available_at) VALUES ('x', '[]', 'default', ?, ?), ('x', '[]', 'default', ?, ?)",
            [...array_fill(0, 2, gmdate('Y-m-d H:i:s', time() - 20 * 60)), ...array_fill(0, 2, gmdate('Y-m-d H:i:s', time() + 3600))],
        );
        ShiftedClock::apply('dev', (string) (-169 * 86400));

        $report = self::getContainer()->get(JobStatus::class)->report();

        self::assertSame([1, 1], [$report->waiting, $report->delayed], 'Waiting and delayed by the system\'s time.');
        self::assertNotNull($report->oldestWaiting);
        self::assertEqualsWithDelta(20 * 60, $report->at->getTimestamp() - $report->oldestWaiting->getTimestamp(), 5, 'Waiting for 20 minutes, in the clock\'s time too.');
    }

    public function testTheDatabaseFillsInNoTimeItself(): void
    {
        $defaults = $this->connection->fetchFirstColumn(
            "SELECT table_name || '.' || column_name FROM information_schema.columns
             WHERE table_schema = 'quire' AND data_type LIKE 'timestamp%' AND column_default IS NOT NULL AND column_default NOT LIKE 'NULL::%'
             ORDER BY 1",
        );

        // Written by a trigger when a path changes; never read
        self::assertSame(['content_path_history.changed_at'], $defaults);
    }

    private function writer(): ContentWriter
    {
        return self::getContainer()->get(ContentWriter::class);
    }
}
