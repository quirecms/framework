<?php

declare(strict_types=1);

namespace Quire\Theme\Console;

use Quire\Theme\Navigation\Menu\Menus;
use Quire\Theme\Navigation\Menu\MenuTree;
use Quire\Theme\Navigation\Menu\StoredMenu;
use Quire\Theme\Themes;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'quire:navigation:show',
    description: 'List the site\'s menus, or show one as JSON',
    help: <<<'HELP'
        Without a name, lists the menus the theme draws and the ones stored for other themes. With one, prints
        what visitors see and the draft, as JSON that <info>quire:navigation:publish --file</info> takes.

          <info>%command.full_name%</info>
          <info>%command.full_name% header</info>
        HELP,
)]
final readonly class ShowMenusCommand
{
    public function __construct(
        private Menus $menus,
        private Themes $themes,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The menu\'s name, e.g. "header"')]
        ?string $menu = null,
    ): int {
        if (null !== $menu) {
            $stored = $this->menus->find($menu);
            $io->writeln(json_encode([
                'menu' => $menu,
                'published' => $stored?->published?->toArray(),
                'draft' => $stored?->draft?->toArray(),
            ], \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));

            return Command::SUCCESS;
        }

        $stored = $this->menus->all();
        $rows = [];

        foreach ($this->themes->menus() as $name => $declared) {
            $rows[] = [$name, $declared->label, $declared->depth, $this->status($stored[$name] ?? null)];
        }

        foreach ($this->menus->notShownBy(null) as $kept) {
            $rows[] = [$kept->name, '', '', $this->status($kept).' (the theme doesn\'t draw it)'];
        }

        if ([] === $rows) {
            $io->writeln('The theme draws no menus: its navigation is the top-level pages.');

            return Command::SUCCESS;
        }

        $io->table(['Menu', 'Label', 'Levels', 'Status'], $rows);

        return Command::SUCCESS;
    }

    private function status(?StoredMenu $menu): string
    {
        $published = $menu?->published;

        return match (true) {
            !$published instanceof MenuTree => 'the theme\'s default (top-level pages)',
            default => \sprintf('published, %d entries', $published->count()),
        }.($menu?->draft instanceof MenuTree ? ', with a draft' : '');
    }
}
