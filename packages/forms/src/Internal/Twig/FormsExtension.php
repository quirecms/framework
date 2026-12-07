<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Twig;

use Quire\Content\Content;
use Quire\Forms\Internal\FormRenderer;
use Twig\Attribute\AsTwigFunction;
use Twig\Markup;

/**
 * quire_form('contact') in a theme's templates.
 *
 * @internal
 */
final readonly class FormsExtension
{
    public function __construct(private FormRenderer $renderer)
    {
    }

    /**
     * @param array{deliver?: Content|string} $options For a form that delivers a file: the item it's in
     */
    #[AsTwigFunction(name: 'quire_form')]
    public function form(string $name, array $options = []): Markup
    {
        $item = $options['deliver'] ?? null;

        return new Markup($this->renderer->render($name, $item instanceof Content ? $item->id : $item), 'UTF-8');
    }
}
