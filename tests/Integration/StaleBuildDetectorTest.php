<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\DBAL\Connection;
use Quire\Extension\Boot\CompileTimeState;
use Quire\Runtime\BackgroundRefresher;
use Quire\Runtime\StaleBuildDetector;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class StaleBuildDetectorTest extends KernelTestCase
{
    private Connection $connection;

    private int $now = 1_000;

    /** @var list<string> */
    private array $spawned = [];

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->executeStatement('DELETE FROM quire.extension');
        $this->connection->executeStatement("INSERT INTO quire.extension (id, enabled, updated_at) VALUES ('acme-comments', true, now()), ('acme-seo', false, now())");
    }

    private function applySchema(): string
    {
        $revision = $this->connection->fetchOne("INSERT INTO quire.schema_revision (status, documents, steps, created_at, applied_at) VALUES ('applied', '[]', '[]', now(), now()) RETURNING id");
        self::assertIsString($revision);
        $this->connection->executeStatement('INSERT INTO quire.schema_head (singleton, revision_id) VALUES (true, ?)', [$revision]);

        return $revision;
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DELETE FROM quire.extension');
        parent::tearDown();
    }

    public function testNothingHappensWhileTheBuildMatches(): void
    {
        $this->request($this->detector($this->current()));

        self::assertSame([], $this->spawned);
    }

    public function testAChangeElsewhereTriggersARefresh(): void
    {
        $detector = $this->detector($this->current());
        $this->connection->executeStatement("UPDATE quire.extension SET enabled = true WHERE id = 'acme-seo'");

        $this->request($detector);

        self::assertCount(1, $this->spawned);
        self::assertStringContainsString('quire:app:refresh', $this->spawned[0]);
    }

    public function testAThemeChangeElsewhereTriggersARefresh(): void
    {
        $detector = $this->detector($this->current());
        $this->connection->executeStatement("INSERT INTO quire.setting (name, value, updated_at) VALUES ('theme.active', '\"acme-dark\"', now())");

        try {
            $this->request($detector);
        } finally {
            $this->connection->executeStatement("DELETE FROM quire.setting WHERE name = 'theme.active'");
        }

        self::assertCount(1, $this->spawned);
    }

    public function testABuildWithTheAdminsContentTypesMatchesUntilTheyChange(): void
    {
        $builtBefore = $this->current();
        $this->applySchema();

        try {
            $this->request($this->detector($this->current()));
            self::assertSame([], $this->spawned, 'Built with them: nothing to do.');

            $this->now += 60;
            $this->request($this->detector($builtBefore));
            self::assertCount(1, $this->spawned, 'Built before them: refreshed.');
        } finally {
            $this->connection->executeStatement('DELETE FROM quire.schema_head');
            $this->connection->executeStatement('DELETE FROM quire.schema_revision');
        }
    }

    public function testTheStateABuildReadsMatchesUntilAnyOfItsInputsChanges(): void
    {
        $this->connection->executeStatement("INSERT INTO quire.setting (name, value, updated_at) VALUES ('theme.active', '\"acme-dark\"', now())");

        try {
            $revision = $this->applySchema();
            $built = CompileTimeState::in($this->connection)->hash();

            self::assertSame(hash('xxh128', 'acme-comments|acme-dark|'.$revision), $built, 'The same hash as before for the same state, so deployed builds stay valid.');
            self::assertFalse($this->detector($built)->isStale());

            $changes = [
                'an extension enabled' => ["UPDATE quire.extension SET enabled = true WHERE id = 'acme-seo'", "UPDATE quire.extension SET enabled = false WHERE id = 'acme-seo'"],
                'an extension disabled' => ["UPDATE quire.extension SET enabled = false WHERE id = 'acme-comments'", "UPDATE quire.extension SET enabled = true WHERE id = 'acme-comments'"],
                'another theme' => ["UPDATE quire.setting SET value = '\"acme-light\"' WHERE name = 'theme.active'", "UPDATE quire.setting SET value = '\"acme-dark\"' WHERE name = 'theme.active'"],
                'the default theme' => ["DELETE FROM quire.setting WHERE name = 'theme.active'", "INSERT INTO quire.setting (name, value, updated_at) VALUES ('theme.active', '\"acme-dark\"', now())"],
                'no content types from the admin' => ['DELETE FROM quire.schema_head', \sprintf("INSERT INTO quire.schema_head (singleton, revision_id) VALUES (true, '%s')", $revision)],
            ];

            foreach ($changes as $change => [$apply, $revert]) {
                $this->connection->executeStatement($apply);
                self::assertTrue($this->detector($built)->isStale(), $change);
                $this->connection->executeStatement($revert);
                self::assertFalse($this->detector($built)->isStale(), $change.', undone');
            }

            $this->connection->executeStatement('DELETE FROM quire.schema_head');
            $this->applySchema();
            self::assertTrue($this->detector($built)->isStale(), 'other content types from the admin');
        } finally {
            $this->connection->executeStatement("DELETE FROM quire.setting WHERE name = 'theme.active'");
            $this->connection->executeStatement('DELETE FROM quire.schema_head');
            $this->connection->executeStatement('DELETE FROM quire.schema_revision');
        }
    }

    public function testChecksAtMostOncePerInterval(): void
    {
        $detector = $this->detector($this->current());
        $this->request($detector);

        $this->connection->executeStatement("UPDATE quire.extension SET enabled = true WHERE id = 'acme-seo'");
        $this->now += 4;
        $this->request($detector);
        self::assertSame([], $this->spawned, 'Not checked again within the interval.');

        ++$this->now;
        $this->request($detector);
        self::assertCount(1, $this->spawned);
    }

    public function testABuildMadeWithoutTheDatabaseIsRefreshedOnceItIsReachable(): void
    {
        $this->request($this->detector('unavailable'));

        self::assertCount(1, $this->spawned);
    }

    public function testPinnedBuildsAndSubRequestsAreNotChecked(): void
    {
        $this->request($this->detector(null));
        $this->request($this->detector('stale'), HttpKernelInterface::SUB_REQUEST);
        $this->request($this->detector('stale', interval: 0));

        self::assertSame([], $this->spawned);
    }

    public function testTheTestEnvironmentIsPinnedSoTheCheckIsOff(): void
    {
        self::assertNull(self::getContainer()->getParameterBag()->all()['quire.extensions.state_hash']);
    }

    /**
     * The hash a build made from the site's state now would have.
     */
    public function testTheSitesRequirementsArePartOfWhatABuildIsFor(): void
    {
        $state = CompileTimeState::in($this->connection, ['acme-media']);
        self::assertSame(['acme-comments', 'acme-media'], $state->enabledIds, 'Enabled though nothing is stored for it.');

        // A build made with them matches while they're required…
        $detector = $this->detector($state->hash(), required: ['acme-media']);
        $this->request($detector);
        self::assertSame([], $this->spawned);

        // …and a build made before the site required one is stale.
        $this->now += 60;
        $this->request($this->detector($this->current(), required: ['acme-media']));
        self::assertCount(1, $this->spawned);
    }

    public function testRequiredAndStoredIsOneEnabledExtension(): void
    {
        self::assertSame(['acme-comments'], CompileTimeState::in($this->connection, ['acme-comments'])->enabledIds);
        self::assertSame($this->current(), CompileTimeState::in($this->connection, ['acme-comments'])->hash(), 'The same build either way.');
    }

    private function current(): string
    {
        return CompileTimeState::in($this->connection)->hash();
    }

    /**
     * @param list<string> $required
     */
    private function detector(?string $builtForHash, int $interval = 5, array $required = []): StaleBuildDetector
    {
        $clock = fn (): int => $this->now;
        $refresher = new BackgroundRefresher('/app', 'prod', spawn: function (string $command): void {
            $this->spawned[] = $command;
        }, clock: $clock);

        return new StaleBuildDetector($this->connection, $refresher, $builtForHash, $interval, $clock, $required);
    }

    private function request(StaleBuildDetector $detector, int $type = HttpKernelInterface::MAIN_REQUEST): void
    {
        $detector(new RequestEvent(self::$kernel ?? self::bootKernel(), Request::create('/'), $type));
    }
}
