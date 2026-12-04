<?php

declare(strict_types=1);

namespace Quire\Database;

use Quire\Extension\Rebuild\AppRebuilderInterface;
use Quire\Extension\Rebuild\RebuildFailedException;
use Quire\Runtime\StaleBuildDetector;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Once Quire's migrations ran on a build made for other extensions than the enabled ones (a production
 * image is built without a database, so it knows core's migrations only): rebuilds the application and
 * runs the rest of the migrations in a new process, which knows the enabled extensions' migrations.
 * Without it, an update that brings a new migration of an enabled extension would leave it pending.
 *
 * The new process must find its build up to date. If it doesn't, it fails instead of rebuilding again,
 * so migrations are never skipped without an error.
 *
 * @internal
 */
#[AsEventListener(event: ConsoleEvents::TERMINATE, priority: -10)]
final readonly class StaleBuildMigrations
{
    /** Set for the processes of the rebuild this starts: a build still stale there is an error */
    public const string REBUILT = 'QUIRE_MIGRATIONS_REBUILT';

    public function __construct(
        private StaleBuildDetector $detector,
        private AppRebuilderInterface $rebuilder,
    ) {
    }

    public function __invoke(ConsoleTerminateEvent $event): void
    {
        if ('quire:migrations:migrate' !== $event->getCommand()?->getName() || Command::SUCCESS !== $event->getExitCode() || !$this->detector->isStale()) {
            return;
        }

        $input = $event->getInput();
        $output = $event->getOutput();

        if ($input->hasOption('dry-run') && false !== $input->getOption('dry-run')) {
            $output->writeln('<comment>This build was made for other extensions or another theme than the site\'s: the migrations of its enabled extensions weren\'t looked at. Run "bin/console quire:app:refresh" first to see them.</comment>');

            return;
        }

        if ('1' === getenv(self::REBUILT)) {
            $output->writeln('<error>The application was rebuilt for the site\'s extensions and theme, but this build still doesn\'t match them, so the migrations of its extensions may not have run. Check "bin/console quire:about", then run "bin/console quire:migrations:migrate" again.</error>');
            $event->setExitCode(Command::FAILURE);

            return;
        }

        $output->writeln('This build was made for other extensions or another theme than the site\'s: rebuilding it, then running the migrations of its extensions…');
        // The rebuild's processes inherit $_ENV (Symfony's Process), so they know they're the rebuild
        $_ENV[self::REBUILT] = '1';

        try {
            $this->rebuilder->rebuild(true, $output->write(...));
        } catch (RebuildFailedException $e) {
            $output->writeln(\sprintf('<error>%s</error>', $e->getMessage()));
            $event->setExitCode(Command::FAILURE);
        } finally {
            unset($_ENV[self::REBUILT]);
        }
    }
}
