<?php

declare(strict_types=1);

namespace Quire\PersonalData\Console;

use Quire\PersonalData\EmailAddress;
use Quire\PersonalData\Internal\PersonalDataRequests;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'quire:personal-data:erase',
    description: 'Erase what the site keeps on an email address',
    help: <<<'HELP'
        Asks every package to erase what it keeps on the address, and lists what each erased and
        what it kept, with the reasons. Accounts are kept until an admin deletes them under Users,
        where their content is given to someone.

        As the operator, you vouch for the person's identity. It can't be undone; copies in backups
        remain until the backups rotate. The request is recorded without the address.
        HELP,
)]
final readonly class EraseCommand
{
    public function __construct(
        private PersonalDataRequests $requests,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The person\'s email address')]
        string $email,
    ): int {
        try {
            $address = EmailAddress::parse($email);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        if (!$io->confirm(\sprintf('Erase what the site keeps on %s? This can\'t be undone.', $address), false)) {
            return Command::SUCCESS;
        }

        $id = $this->requests->create(PersonalDataRequests::ERASE, $address, PersonalDataRequests::BY_OPERATOR, null, null);
        $status = $this->requests->run($id);
        $progress = $this->requests->get($id)['progress'];
        $rows = [];

        foreach ($progress as $state) {
            if (\is_array($state)) {
                $rows[] = [\is_string($state['label'] ?? null) ? $state['label'] : '?', \is_int($state['removed'] ?? null) ? $state['removed'] : 0, \is_int($state['retained'] ?? null) ? $state['retained'] : 0, implode(' ', \is_array($state['reasons'] ?? null) ? array_filter($state['reasons'], is_string(...)) : [])];
            }
        }

        $io->table(['Part', 'Erased', 'Kept', 'Why kept'], $rows);

        if (PersonalDataRequests::DONE === $status) {
            $this->requests->end($id, PersonalDataRequests::DONE);
        }

        return match ($status) {
            PersonalDataRequests::DONE => (static function () use ($io): int {
                $io->success('Erased.');

                return Command::SUCCESS;
            })(),
            PersonalDataRequests::NEEDS_ADMIN => (static function () use ($io): int {
                // Nothing more to run: the account waits for an admin, as the table says
                $io->warning('Erased, except what\'s kept above: an admin must act on it.');

                return Command::SUCCESS;
            })(),
            default => (static function () use ($io, $id): int {
                $io->error(\sprintf('The erase failed (request %s). Run it again to resume; the site\'s log says what failed.', $id));

                return Command::FAILURE;
            })(),
        };
    }
}
