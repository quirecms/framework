<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Console;

use Quire\Content\Exception\ContentNotFoundException;
use Quire\Media\Internal\Action\ActionRefusedException;
use Quire\Media\Internal\Action\Refusals;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Runs the library's commands, and says why one can't be done instead of failing with an exception.
 *
 * @internal
 */
final readonly class LibraryConsole
{
    public function __construct(
        private Refusals $refusals,
    ) {
    }

    /**
     * @param \Closure(): int $command
     */
    public function run(SymfonyStyle $io, \Closure $command): int
    {
        try {
            return $this->refusals->explained($command, operator: true);
        } catch (ActionRefusedException|ContentNotFoundException|\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
    }
}
