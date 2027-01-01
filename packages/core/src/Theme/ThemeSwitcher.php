<?php

declare(strict_types=1);

namespace Quire\Theme;

use Quire\Extension\Rebuild\AppRebuilderInterface;
use Quire\Extension\Rebuild\RebuildFailedException;
use Quire\Extension\Rebuild\RebuildOutcome;
use Quire\Theme\Exception\ThemeException;
use Quire\Theme\Navigation\Menu\Menus;

/**
 * Changes the site's theme and rebuilds the application for it: what quire:theme:use does, for admin
 * interfaces too. Other servers notice the change and rebuild by themselves.
 *
 * @api
 */
final readonly class ThemeSwitcher
{
    public function __construct(
        private Themes $themes,
        private AppRebuilderInterface $rebuilder,
        private ?Menus $menus = null,
    ) {
    }

    /**
     * @param string|null            $id     The theme's ID; null for Quire's built-in templates
     * @param \Closure(string): void $output What the rebuild prints, then the stored menus the theme doesn't draw
     *
     * @return bool Whether anything changed: false when the site uses the theme already
     *
     * @throws ThemeException         when the theme can't be used, e.g. it isn't installed
     * @throws RebuildFailedException after the previous theme, or else Quire's built-in templates, are set again
     */
    public function use(?string $id, \Closure $output): bool
    {
        $previous = $this->themes->selected();

        if ($id === $previous && null === $this->themes->problem()) {
            return false;
        }

        $this->themes->use($id);
        $output("Rebuilding the application…\n");

        try {
            $this->rebuilder->rebuild(true, $output);
        } catch (RebuildFailedException $e) {
            // Don't leave a theme set whose extenders or migrations failed.
            $outcome = RebuildOutcome::PutBack;

            try {
                $this->themes->use($previous);
            } catch (ThemeException) {
                if (Themes::DEFAULT === $previous) {
                    $this->themes->useDefault();
                } else {
                    $this->themes->use(null);
                }

                // A default theme that isn't installed is how a site says it uses the built-in templates
                if (Themes::DEFAULT !== $previous || isset($this->themes->installed()[Themes::DEFAULT])) {
                    $outcome = RebuildOutcome::BuiltIn;
                }
            }

            $message = $e->getMessage().(RebuildOutcome::PutBack === $outcome
                ? ' The previous theme is back in use.'
                : ' The previous theme can\'t be used either, so the site uses Quire\'s built-in templates.');

            try {
                $this->rebuilder->rebuild(false, $output);
            } catch (RebuildFailedException $again) {
                throw new RebuildFailedException(\sprintf('%s But rebuilding the application for that failed too: %s', $message, $again->getMessage()), $e->getCode(), previous: $e, outcome: $outcome);
            }

            throw new RebuildFailedException($message, $e->getCode(), previous: $e, outcome: $outcome, rebuilt: true);
        }

        foreach ($this->menus?->notShownBy($id) ?? [] as $menu) {
            $output(\sprintf("The theme doesn't draw the menu \"%s\": it's kept, and shows again with a theme that draws a menu of that name.\n", $menu->name));
        }

        return true;
    }
}
