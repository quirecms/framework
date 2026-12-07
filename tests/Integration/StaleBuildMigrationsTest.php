<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\DBAL\Connection;
use Quire\Database\StaleBuildMigrations;
use Quire\Extension\Boot\CompileTimeState;
use Quire\Extension\Rebuild\AppRebuilderInterface;
use Quire\Extension\Rebuild\RebuildFailedException;
use Quire\Runtime\BackgroundRefresher;
use Quire\Runtime\StaleBuildDetector;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Quire's migrations on a build made for other extensions than the enabled ones (a production image,
 * built without a database): the application is rebuilt and the rest of the migrations run in it, or
 * the command fails. Never a success with an enabled extension's migrations left out.
 */
final class StaleBuildMigrationsTest extends KernelTestCase
{
    private Connection $connection;

    /** @var list<array{migrate: bool, marker: string|null}> */
    private array $rebuilds = [];

    private bool $failRebuild = false;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->executeStatement('DELETE FROM quire.extension');
        $this->connection->executeStatement("INSERT INTO quire.extension (id, enabled, updated_at) VALUES ('acme-comments', true, '2026-12-04 12:00:00+00')");
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DELETE FROM quire.extension');
        putenv(StaleBuildMigrations::REBUILT);
        parent::tearDown();
    }

    public function testABuildForTheEnabledExtensionsIsLeftAlone(): void
    {
        [$event, $output] = $this->migrated($this->current());

        self::assertSame([], $this->rebuilds);
        self::assertSame(Command::SUCCESS, $event->getExitCode());
        self::assertSame('', $output->fetch());
    }

    public function testAStaleBuildIsRebuiltAndTheRestMigratedThere(): void
    {
        // As a production image is built: no extensions, while the site has one enabled
        [$event, $output] = $this->migrated(CompileTimeState::hashOf([], null, null));

        self::assertSame([['migrate' => true, 'marker' => '1']], $this->rebuilds, 'One rebuild, with migrations, whose processes know they are the rebuild.');
        self::assertSame(Command::SUCCESS, $event->getExitCode());
        self::assertStringContainsString('rebuilding it, then running the migrations of its extensions', $output->fetch());
        self::assertArrayNotHasKey(StaleBuildMigrations::REBUILT, $_ENV, 'The marker is only for the rebuild\'s processes.');
    }

    public function testAFailedRebuildFailsTheCommand(): void
    {
        $this->failRebuild = true;

        [$event, $output] = $this->migrated(CompileTimeState::hashOf([], null, null));

        self::assertSame(Command::FAILURE, $event->getExitCode());
        self::assertStringContainsString('"bin/console quire:migrations:migrate" failed with exit code 1.', $output->fetch());
        self::assertArrayNotHasKey(StaleBuildMigrations::REBUILT, $_ENV);
    }

    public function testStillStaleInTheRebuildFailsInsteadOfRebuildingAgain(): void
    {
        putenv(StaleBuildMigrations::REBUILT.'=1');

        [$event, $output] = $this->migrated(CompileTimeState::hashOf([], null, null));

        self::assertSame([], $this->rebuilds);
        self::assertSame(Command::FAILURE, $event->getExitCode());
        self::assertStringContainsString('this build still doesn\'t match them', $output->fetch());
    }

    public function testADryRunSaysWhatItDidntLookAtAndChangesNothing(): void
    {
        [$event, $output] = $this->migrated(CompileTimeState::hashOf([], null, null), ['--dry-run' => true]);

        self::assertSame([], $this->rebuilds);
        self::assertSame(Command::SUCCESS, $event->getExitCode());
        self::assertStringContainsString('the migrations of its enabled extensions weren\'t looked at', $output->fetch());
    }

    public function testAFailedMigrationIsLeftAsItFailed(): void
    {
        [$event] = $this->migrated(CompileTimeState::hashOf([], null, null), exitCode: Command::FAILURE);

        self::assertSame([], $this->rebuilds);
        self::assertSame(Command::FAILURE, $event->getExitCode());
    }

    public function testOtherCommandsAreLeftAlone(): void
    {
        [$event] = $this->migrated(CompileTimeState::hashOf([], null, null), command: 'quire:migrations:status');

        self::assertSame([], $this->rebuilds);
        self::assertSame(Command::SUCCESS, $event->getExitCode());
    }

    public function testAPinnedBuildIsNeverStale(): void
    {
        $this->migrated(null);

        self::assertSame([], $this->rebuilds);
    }

    public function testTheListenerIsRegisteredAfterThePinnedState(): void
    {
        $listeners = self::getContainer()->get('event_dispatcher')->getListeners('console.terminate');
        $classes = array_map(static fn (mixed $listener): string => \is_array($listener) && \is_object($listener[0]) ? $listener[0]::class : (\is_object($listener) ? $listener::class : ''), $listeners);

        self::assertContains(StaleBuildMigrations::class, $classes);
        self::assertGreaterThan(array_search(\Quire\Extension\State\PinnedStateListener::class, $classes, true), array_search(StaleBuildMigrations::class, $classes, true));
    }

    /**
     * The hash the build would have, made from the site's state now.
     */
    private function current(): string
    {
        return CompileTimeState::hashOf(['acme-comments'], CompileTimeState::activeThemeIn($this->connection), null);
    }

    /**
     * Dispatches the end of a command to the listener, as the console does.
     *
     * @param array<string, mixed> $options
     *
     * @return array{ConsoleTerminateEvent, BufferedOutput}
     */
    private function migrated(?string $builtForHash, array $options = [], int $exitCode = Command::SUCCESS, string $command = 'quire:migrations:migrate'): array
    {
        $refresher = new BackgroundRefresher('/app', 'prod', spawn: static function (): void {
        });
        $rebuilder = new readonly class($this) implements AppRebuilderInterface {
            public function __construct(private StaleBuildMigrationsTest $test)
            {
            }

            public function rebuild(bool $migrate, \Closure $output): void
            {
                $this->test->recordRebuild($migrate);
            }
        };

        $listener = new StaleBuildMigrations(new StaleBuildDetector($this->connection, $refresher, $builtForHash, 5), $rebuilder);
        $input = new ArrayInput($options, new InputDefinition([new InputOption('dry-run', null, InputOption::VALUE_NONE)]));
        $output = new BufferedOutput();
        $event = new ConsoleTerminateEvent(new Command($command), $input, $output, $exitCode);

        $listener($event);

        return [$event, $output];
    }

    /**
     * @internal for the rebuilder above
     */
    public function recordRebuild(bool $migrate): void
    {
        $marker = $_ENV[StaleBuildMigrations::REBUILT] ?? null;
        $this->rebuilds[] = ['migrate' => $migrate, 'marker' => \is_string($marker) ? $marker : null];

        if ($this->failRebuild) {
            throw new RebuildFailedException('"bin/console quire:migrations:migrate" failed with exit code 1.');
        }
    }
}
