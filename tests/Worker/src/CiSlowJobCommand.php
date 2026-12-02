<?php

declare(strict_types=1);

namespace App\Ci;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * CI only: queues a CiSlowJob for the worker.
 */
#[AsCommand(name: 'ci:slow-job', description: 'Queue a job that takes a few seconds (CI only)')]
final readonly class CiSlowJobCommand
{
    public function __construct(private MessageBusInterface $bus)
    {
    }

    public function __invoke(
        #[Argument(description: 'The file the job writes "started" and "finished" in')]
        string $marker,
        #[Argument(description: 'How long the job takes, in seconds')]
        int $seconds,
    ): int {
        $this->bus->dispatch(new CiSlowJob($marker, $seconds));

        return Command::SUCCESS;
    }
}
