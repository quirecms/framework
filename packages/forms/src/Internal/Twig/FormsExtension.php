<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Twig;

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

    #[AsTwigFunction(name: 'quire_form')]
    public function form(string $name): Markup
    {
        return new Markup($this->renderer->render($name), 'UTF-8');
    }
}
