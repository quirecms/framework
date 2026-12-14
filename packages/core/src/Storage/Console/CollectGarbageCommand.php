<?php

declare(strict_types=1);

namespace Quire\Storage\Console;

use Psr\Clock\ClockInterface;
use Quire\Storage\Internal\GarbageCollector;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'quire:storage:gc',
    description: 'Delete stored files that nothing uses any more',
    help: <<<'HELP'
        Deletes stored objects that no table has referenced for the grace period, and files on the disks
        that no object records (e.g. from uploads whose transaction was rolled back) and that are older
        than it:

          <info>%command.full_name% --dry-run</info>   (list what would be deleted, and change nothing)
          <info>%command.full_name% --grace="7 days"</info>

        An object's grace period counts from the first run that finds it unused, so that run keeps it.
        Run it regularly, e.g. daily from cron. Make the grace period at least as long as you keep
        backups that don't contain the files.
        HELP,
)]
final readonly class CollectGarbageCommand
{
    public function __construct(
        private GarbageCollector $collector,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Only delete what has been unused for at least this long')]
        string $grace = '1 day',
        #[Option(description: 'List what would be deleted, and delete nothing')]
        bool $dryRun = false,
    ): int {
        $now = $this->clock->now();

        try {
            $before = $now->modify('-'.ltrim($grace, '+-'));
        } catch (\Exception) {
            $io->error(\sprintf('--grace takes a duration, e.g. "1 day" or "12 hours"; "%s" isn\'t one.', $grace));

            return Command::FAILURE;
        }

        if ($before > $now) {
            $io->error('--grace must not be negative.');

            return Command::FAILURE;
        }

        $done = $this->collector->collect($before, $dryRun, $io->isVerbose() || $dryRun ? $io->writeln(...) : null);

        $io->success(\sprintf(
            '%s %d unused object(s) and %d unrecorded file(s), unused since before %s.',
            $dryRun ? 'Would delete' : 'Deleted',
            $done['objects'],
            $done['files'],
            $before->format('Y-m-d H:i'),
        ));

        if ($done['kept'] > 0) {
            $io->note(\sprintf('%d more unused object(s) are kept for now: the grace period counts from the first run that finds an object unused, and starts over when it\'s used again.', $done['kept']));
        }

        return Command::SUCCESS;
    }
}
