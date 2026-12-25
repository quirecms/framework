<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Console;

use Quire\Media\Internal\Library\Library;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[AsCommand(name: 'quire:media:restore', description: 'Brings a file back from the library\'s trash')]
final readonly class RestoreCommand
{
    public function __construct(
        private Library $library,
        private LibraryConsole $console,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The file\'s ID')]
        string $file,
    ): int {
        return $this->console->run($io, function () use ($io, $file): int {
            $io->success(\sprintf('"%s" is in the library.', $this->library->restore($file)->name));

            return Command::SUCCESS;
        });
    }
}
