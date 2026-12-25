<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Console;

use Quire\Content\ContentFiles;
use Quire\Content\File\FileUse;
use Quire\Media\Internal\Library\Library;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[AsCommand(name: 'quire:media:replace', description: 'Puts another file of the library in every place that uses one, or in none')]
final readonly class ReplaceCommand
{
    public function __construct(
        private Library $library,
        private ContentFiles $files,
        private LibraryConsole $console,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The ID of the file to replace')]
        string $file,
        #[Argument(description: 'The ID of the file to use instead')]
        string $with,
    ): int {
        return $this->console->run($io, function () use ($io, $file, $with): int {
            $uses = $this->files->uses([$file])[$file] ?? [];
            $trashed = \count(array_filter($uses, static fn (FileUse $use): bool => $use->trashed));
            $io->text(\sprintf('The file is used in %d place(s). Items get a revision each, and changes that were approved wait for a review again.', \count($uses) - $trashed));

            if ($trashed > 0) {
                $io->text(\sprintf('%d place(s) in the trash keep the old file, and until they\'re gone it can\'t be deleted.', $trashed));
            }

            if (!$io->confirm('Replace it?', false)) {
                $io->text('Nothing was changed.');

                return Command::FAILURE;
            }

            $replaced = $this->library->replace($file, $with);
            $io->success(\sprintf('Replaced in %d place(s). The old file is still in the library.', \count($replaced->places)));

            if ([] !== $replaced->backInReview) {
                $io->note(\sprintf('Changes that wait for a review again: %s', implode(', ', $replaced->backInReview)));
            }

            return Command::SUCCESS;
        });
    }
}
