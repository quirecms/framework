<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Console;

use Quire\Media\Internal\Takedown;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[AsCommand(name: 'quire:media:takedown', description: 'Removes a file now, from content, its revisions and pending changes')]
final readonly class TakedownCommand
{
    public function __construct(
        private Takedown $takedown,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The stored file\'s ID')]
        string $id,
        #[Option(description: 'Why, for the audit log: e.g. "consent withdrawn" or "copyright claim"')]
        string $reason = '',
    ): int {
        if ('' === trim($reason)) {
            $io->error('Say why with --reason, e.g. --reason="consent withdrawn". It goes in the audit log.');

            return Command::INVALID;
        }

        $uses = $this->takedown->uses($id);
        $io->text(\sprintf('The file is used by %d item(s), %d kept revision(s) and %d pending change(s). They lose it, and it\'s deleted now.', \count($uses['items']), $uses['revisions'], $uses['pending']));

        if (!$io->confirm('Remove it?', false)) {
            $io->text('Nothing was changed.');

            return Command::FAILURE;
        }

        try {
            $this->takedown->remove($id, trim($reason));
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success('The file is removed, and the audit log says why.');
        $io->note('Copies already in browsers, CDNs and backups aren\'t deleted. Restoring an older backup brings the file back: remove it again afterwards.');

        return Command::SUCCESS;
    }
}
