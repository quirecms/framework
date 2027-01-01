<?php

declare(strict_types=1);

namespace Quire\Theme\Internal;

use Quire\Extension\ExtensionManifest;
use Quire\Theme\Exception\ThemeException;
use Quire\Theme\Exception\ThemeRefusal;

/**
 * Resolves a theme and the themes it inherits from.
 *
 * @internal
 */
final class ThemeChain
{
    /**
     * @param array<string, ExtensionManifest> $themes            The installed themes, by ID
     * @param list<string>                     $enabledExtensions IDs of the extensions that run
     *
     * @return list<ExtensionManifest> The theme first, then its parent, the parent's parent, …
     *
     * @throws ThemeException when the theme or one of its parents isn't installed, they inherit in a
     *                        circle, or one of them requires an extension that doesn't run
     */
    public static function resolve(array $themes, string $id, array $enabledExtensions): array
    {
        $chain = [];
        $current = $id;

        while (null !== $current) {
            if (isset($chain[$current])) {
                throw new ThemeException(\sprintf('The themes %s inherit from each other in a circle.', implode(' → ', array_map(static fn (string $id): string => '"'.$id.'"', [...array_keys($chain), $current]))), refusal: ThemeRefusal::Circle, theme: $id);
            }

            $theme = $themes[$current] ?? throw [] === $chain ? new ThemeException(\sprintf('No theme with ID "%s" is installed.%s', $id, [] === $themes ? ' Install one with "composer require <package>".' : \sprintf(' Installed: "%s".', implode('", "', array_keys($themes)))), refusal: ThemeRefusal::NotInstalled, theme: $id) : new ThemeException(\sprintf('The theme "%s" inherits from "%s", which isn\'t installed. Install it with Composer.', array_key_last($chain), $current), refusal: ThemeRefusal::ParentNotInstalled, theme: array_key_last($chain), needs: $current);

            foreach ($theme->requires as $required) {
                if (!\in_array($required, $enabledExtensions, true)) {
                    throw new ThemeException(\sprintf('The theme "%s" requires the extension "%s". Enable it with "bin/console quire:extension:enable %2$s" first.', $theme->id, $required), refusal: ThemeRefusal::ExtensionNotRunning, theme: $theme->id, needs: $required);
                }
            }

            $chain[$current] = $theme;
            $current = $theme->parent;
        }

        return array_values($chain);
    }

    /**
     * The themes of a chain whose stylesheets don't load: those above a theme that doesn't want its
     * parents' stylesheets ("parent_stylesheets": false). Their templates, settings and files still do.
     *
     * @param list<ExtensionManifest> $chain The theme first, then its parents, as resolve() returns it
     *
     * @return list<string> Their IDs
     */
    public static function withoutStylesheets(array $chain): array
    {
        $ids = [];
        $loads = true;

        foreach ($chain as $theme) {
            if (!$loads) {
                $ids[] = $theme->id;
            }

            $loads = $loads && $theme->parentStylesheets;
        }

        return $ids;
    }
}
