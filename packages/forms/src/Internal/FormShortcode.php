<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

use Quire\Formatter\FormatContext;
use Quire\Formatter\Shortcode;
use Quire\Formatter\ShortcodeInterface;

/**
 * [[form name=contact]]: the form in a page. Its HTML comes from the form's templates, which escape what
 * they print; a name no form has shows nothing.
 *
 * @internal
 */
final readonly class FormShortcode implements ShortcodeInterface
{
    public function __construct(private FormRenderer $renderer)
    {
    }

    public function render(Shortcode $shortcode, FormatContext $context): string
    {
        $name = $shortcode->attribute('name') ?? '';

        return 1 === preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $name) ? $this->renderer->render($name) : '';
    }
}
