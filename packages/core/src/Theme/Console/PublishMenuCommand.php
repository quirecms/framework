<?php

declare(strict_types=1);

namespace Quire\Theme\Console;

use Quire\Theme\Navigation\Menu\InvalidMenuException;
use Quire\Theme\Navigation\Menu\Menus;
use Quire\Theme\Navigation\Menu\MenuTree;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'quire:navigation:publish',
    description: 'Publish one of the site\'s menus',
    help: <<<'HELP'
        Makes a menu what visitors see, and records it in the audit log.
        A publish is undone from the admin's Activity page, by someone who may change the menus;
        from here, publish the earlier menu again.

          <info>%command.full_name% header --file=header.json</info>   (a menu written as JSON; "-" reads it from the input)
          <info>%command.full_name% header --draft</info>              (the draft edited in the admin)
          <info>%command.full_name% header --default</info>            (back to the theme's default: the top-level pages)

        A menu is a list of entries, each going to an item, a content type's list or a link, with the entries
        under it:

          [{"target": {"content": "<item ID>"}, "children": [{"target": {"url": "/visit"}, "title": "Visiting us"}]},
           {"target": {"list": "post"}, "title": "Blog"}]

        See the menus with <info>quire:navigation:show</info>.
        HELP,
)]
final readonly class PublishMenuCommand
{
    public function __construct(
        private Menus $menus,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The menu\'s name, e.g. "header"')]
        string $menu,
        #[Option(description: 'A file with the menu as JSON; "-" for the input')]
        ?string $file = null,
        #[Option(description: 'Publish the menu\'s draft')]
        bool $draft = false,
        #[Option(description: 'Back to the theme\'s default menu')]
        bool $default = false,
    ): int {
        if (1 !== \count(array_filter([null !== $file, $draft, $default]))) {
            $io->error('Give one of --file, --draft or --default.');

            return Command::FAILURE;
        }

        $stored = $this->menus->find($menu);

        try {
            $tree = match (true) {
                null !== $file => MenuTree::fromJson($this->read($file)),
                $draft => $stored->draft ?? throw new InvalidMenuException(\sprintf('The menu "%s" has no draft.', $menu)),
                default => null,
            };

            if ($tree instanceof MenuTree ? $stored?->published?->equals($this->menus->checked($menu, $tree)) ?? false : !$stored?->published instanceof MenuTree) {
                $io->success('Nothing to publish: visitors see this menu already.');

                return Command::SUCCESS;
            }

            // What the action "navigation.publish" runs, recorded in the audit log as the command line's.
            $this->menus->publish($menu, $tree, null);
        } catch (InvalidMenuException|\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success($tree instanceof MenuTree ? \sprintf('The menu "%s" is published, with %d %s.', $menu, $tree->count(), 1 === $tree->count() ? 'entry' : 'entries') : \sprintf('The menu "%s" is the theme\'s default again.', $menu));

        return Command::SUCCESS;
    }

    private function read(string $file): string
    {
        $json = '-' === $file ? stream_get_contents(\STDIN) : (is_file($file) && is_readable($file) ? file_get_contents($file) : false);

        return false === $json ? throw new \RuntimeException(\sprintf('Can\'t read "%s".', $file)) : $json;
    }
}
