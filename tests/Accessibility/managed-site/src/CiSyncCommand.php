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
 * CI only: writes one "synced_doc", as a sync would, and prints its ID.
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
        $doc = $this->managed->write('site', fn (): Content => $this->content->create(new CreateContent(
            'synced_doc',
            'Install the server behind a proxy that ends TLS, step by step',
            body: "Run the installer.\n\nThen open the address it prints.",
            excerpt: 'From an empty machine to a site.',
            fields: ['version' => '1.2.0', 'html_url' => 'https://example.org/docs/install'],
        )));
        $io->writeln($doc->id);

        return Command::SUCCESS;
    }
}
