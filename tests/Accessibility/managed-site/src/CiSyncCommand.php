<?php

declare(strict_types=1);

namespace App\Ci;

use Quire\Content\Command\CreateContent;
use Quire\Content\Content;
use Quire\Content\ContentWriter;
use Quire\Content\ManagedContent;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * CI only: writes a "synced_doc" and its older version, as a sync would, and prints the newest one's ID.
 */
#[AsCommand('ci:sync', 'CI only: writes a synced doc and prints its ID')]
final readonly class CiSyncCommand
{
    public function __construct(
        private ManagedContent $managed,
        private ContentWriter $content,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $write = fn (string $version, bool $latest): Content => $this->managed->write('site', fn (): Content => $this->content->create(new CreateContent(
            'synced_doc',
            'Install the server behind a proxy that ends TLS, step by step',
            body: "Run the installer.\n\nThen open the address it prints.",
            excerpt: 'From an empty machine to a site.',
            fields: ['version' => $version, 'html_url' => 'https://example.org/docs/install', 'path' => 'install', 'latest' => $latest],
        )));
        $write('1.1.0', false);
        $io->writeln($write('1.2.0', true)->id);

        return Command::SUCCESS;
    }
}
