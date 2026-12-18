<?php

declare(strict_types=1);

namespace Quire\Theme\Action;

use Quire\Action\ActionDefinition;
use Quire\Action\ActionInterface;
use Quire\Action\Arguments;
use Quire\Action\CommandLine;
use Quire\Action\Internal\Access;
use Quire\Action\Parameter;
use Quire\Action\ParameterType;
use Quire\Theme\Navigation\Menu\Menus;
use Quire\Theme\Navigation\Menu\MenuTree;

/**
 * "navigation.publish": make a menu what visitors see, in one write: a tree in its stored form (see
 * {@see MenuTree}), or none to show the theme's default menu again. Undoing a publish publishes the menu
 * that was there before, through this action.
 *
 * @internal
 */
final readonly class PublishMenu implements ActionInterface
{
    public function __construct(
        private Menus $menus,
        private Access $access,
    ) {
    }

    public function definition(): ActionDefinition
    {
        return new ActionDefinition('Publish a menu', [
            new Parameter('menu', ParameterType::Text, 'Menu, e.g. "header"'),
            new Parameter('tree', ParameterType::Value, 'Its entries; none for the theme\'s default menu', required: false),
        ], command: 'quire:navigation:publish');
    }

    public function denied(Arguments $arguments): ?string
    {
        return $this->access->denied(Access::NAVIGATION);
    }

    /**
     * @throws \Quire\Theme\Navigation\Menu\InvalidMenuException when the menu can't be stored
     */
    public function run(Arguments $arguments): null
    {
        $tree = $arguments->value('tree');
        $this->menus->publish($arguments->string('menu'), null === $tree ? null : MenuTree::fromArray($tree), $this->access->actor()?->id);

        return null;
    }

    /**
     * The command for going back to the theme's default menu; none for a tree, which a command line can't
     * carry (the console publishes one from a file).
     */
    public function commandLine(Arguments $arguments): ?string
    {
        return null === $arguments->value('tree') ? CommandLine::of('quire:navigation:publish', [$arguments->string('menu')], options: ['default' => true]) : null;
    }
}
