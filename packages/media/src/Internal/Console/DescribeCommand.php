<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Console;

use Quire\Media\Internal\Library\AltTexts;
use Quire\Media\Internal\Library\Library;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[AsCommand(name: 'quire:media:describe', description: 'Renames a file of the library, or says what an image shows')]
final readonly class DescribeCommand
{
    public function __construct(
        private Library $library,
        private AltTexts $texts,
        private LibraryConsole $console,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The file\'s ID')]
        string $file,
        #[Option(description: 'Its new name')]
        ?string $name = null,
        #[Option(description: 'The alt text\'s language, e.g. "en"')]
        ?string $language = null,
        #[Option(description: 'What the image shows, for items that say nothing of their own; an empty text removes it')]
        ?string $alt = null,
    ): int {
        if ((null === $language) !== (null === $alt) || (null === $name && null === $alt)) {
            $io->error('Give a --name, or an alt text with its language, e.g. --language=en --alt="A lake at dusk".');

            return Command::INVALID;
        }

        return $this->console->run($io, function () use ($io, $file, $name, $language, $alt): int {
            $relying = null !== $language && '' === trim((string) $alt) ? \count($this->texts->relyingOn($file, $language)) : 0;

            if ($relying > 0 && !$io->confirm(\sprintf('%d place(s) show this text and would have none. Remove it?', $relying), false)) {
                $io->text('Nothing was changed.');

                return Command::FAILURE;
            }

            $after = $this->library->describe($file, $name, null === $language ? [] : [$language => $alt]);
            $io->success(\sprintf('"%s" is saved.', $after->name));

            return Command::SUCCESS;
        });
    }
}
