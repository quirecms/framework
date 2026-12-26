<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Console;

use Quire\Media\Internal\Library\ExistingImages;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[AsCommand(name: 'quire:media:add-existing', description: 'Adds the images that are only on their own items to the library, for other items to use too')]
final readonly class AddExistingCommand
{
    public function __construct(
        private ExistingImages $images,
        private LibraryConsole $console,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        return $this->console->run($io, function () use ($io): int {
            $done = 0;

            do {
                $result = $this->images->add(null, forPerson: false);
                $done += $result->added;
            } while ($result->added > 0 && $result->more);

            $io->success(0 === $done ? 'Every image that can be is in the library.' : \sprintf('Added %d image(s) to the library.', $done));

            return Command::SUCCESS;
        });
    }
}
