<?php

declare(strict_types=1);

namespace Quire\Schema\Internal;

use Doctrine\DBAL\Connection;
use Quire\Schema\Job\ApplySchemaSteps;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Once the migrations ran (an install, an update, a restore): sends the job that moves the data of schema
 * changes, if one is still open. A backup holds no job queue, so a change restored mid-way would
 * otherwise wait for the hourly run.
 *
 * @internal
 */
#[AsEventListener(event: ConsoleEvents::TERMINATE, priority: -20)]
final readonly class ResumeSchemaStepsAfterMigrations
{
    public function __construct(
        private Connection $connection,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(ConsoleTerminateEvent $event): void
    {
        if ('quire:migrations:migrate' !== $event->getCommand()?->getName() || Command::SUCCESS !== $event->getExitCode()) {
            return;
        }

        $open = $this->connection->fetchOne(
            "SELECT EXISTS (SELECT 1 FROM quire.schema_revision WHERE status = 'applied' AND jsonb_path_exists(steps, '$[*] ? (@.phase == \"data\" || @.phase == \"contract\")'))",
        );

        if (true === $open) {
            $this->bus->dispatch(new ApplySchemaSteps());
        }
    }
}
