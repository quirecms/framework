<?php

declare(strict_types=1);

namespace Quire\Theme\Navigation;

/**
 * A menu a theme draws, as it declares it in "extra.quire.theme.menus": its name, which templates ask for
 * (`quire_navigation('footer')`) and menus are stored by, what people call it, where it appears, and how
 * many levels the theme draws.
 *
 * @api
 */
final readonly class ThemeMenu
{
    public function __construct(
        public string $name,
        public string $label,
        public ?string $description = null,
        public int $depth = 1,
    ) {
    }
}
