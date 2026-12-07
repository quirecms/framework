<?php

declare(strict_types=1);

namespace Quire\PersonalData\Console;

use Quire\PersonalData\EmailAddress;
use Quire\PersonalData\Internal\PersonalDataRequests;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'quire:personal-data:export',
    description: 'Export everything the site keeps on an email address, as JSON',
    help: <<<'HELP'
        Collects what every package keeps on the address (the account, emails not sent yet, and
        what extensions add) into one JSON document, for a person who asked what the site has on
        them. It holds their own data only.

        As the operator, you vouch for the person's identity: nothing is mailed to them. The
        request is recorded without the address once it's done.
        HELP,
)]
final readonly class ExportCommand
{
    public function __construct(
        private PersonalDataRequests $requests,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The person\'s email address')]
        string $email,
        #[Option('Write the JSON to this file instead of the output', shortcut: 'o')]
        ?string $output = null,
    ): int {
        try {
            $address = EmailAddress::parse($email);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        $id = $this->requests->create(PersonalDataRequests::EXPORT, $address, PersonalDataRequests::BY_OPERATOR, null, null);
        $status = $this->requests->run($id);

        if (PersonalDataRequests::DONE !== $status) {
            $io->error(\sprintf('The export failed (request %s). Run it again to resume; the site\'s log says what failed.', $id));

            return Command::FAILURE;
        }

        $json = json_encode($this->requests->exportDocument($id), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n";
        $this->requests->end($id, PersonalDataRequests::DONE);

        if (null === $output) {
            $io->write($json, false, SymfonyStyle::OUTPUT_RAW);

            return Command::SUCCESS;
        }

        if (false === @file_put_contents($output, $json)) {
            $io->error(\sprintf('Can\'t write "%s".', $output));

            return Command::FAILURE;
        }

        @chmod($output, 0o600);
        $io->success(\sprintf('Written to %s, readable only by you. It\'s the person\'s data: hand it to them only, then delete it.', $output));

        return Command::SUCCESS;
    }
}
