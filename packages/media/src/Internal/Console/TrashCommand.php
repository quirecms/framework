<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Console;

use Quire\Media\Internal\Library\Library;
use Quire\Media\MediaSettings;
use Quire\Settings\Settings;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[AsCommand(name: 'quire:media:trash', description: 'Moves a file of the library to its trash, unless something uses it')]
final readonly class TrashCommand
{
    public function __construct(
        private Library $library,
        private LibraryConsole $console,
        private Settings $settings,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The file\'s ID')]
        string $file,
    ): int {
        return $this->console->run($io, function () use ($io, $file): int {
            $io->success(\sprintf('"%s" is in the trash, and is deleted for good after %d days. To take it back: quire:media:restore %s', $this->library->trash($file)->name, $this->settings->getInt(MediaSettings::TRASH_DAYS), $file));

            return Command::SUCCESS;
        });
    }
}
