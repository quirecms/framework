<?php

declare(strict_types=1);

namespace Quire\Theme\Internal;

use Quire\Extension\ExtensionManifest;
use Quire\Extension\InstalledExtensions;
use Quire\Theme\ThemeCheckInterface;
use Quire\Theme\ThemeProblem;

/**
 * A theme that leaves out its parents' stylesheets ("parent_stylesheets": false) still renders their
 * templates, which print a few classes every theme must style: without a rule for them, hidden elements
 * show, text meant for screen readers shows, and the skip link sits on every page. Screenshots don't
 * catch it, so the stylesheets that still load are read for a rule of each.
 *
 * @internal
 */
final readonly class OwnLookCheck implements ThemeCheckInterface
{
    /** What the templates print, by the selector a stylesheet must have */
    private const array REQUIRED = [
        '[hidden]' => '#\[hidden\]#',
        '.visually-hidden' => '#\.visually-hidden(?![\w-])#',
        '.skip-link' => '#\.skip-link(?![\w-])#',
    ];

    public function __construct(private InstalledExtensions $installed)
    {
    }

    public function rendersTheme(): bool
    {
        return false;
    }

    public function check(string $theme, array $templates): array
    {
        $chain = $this->chain($theme);
        $loading = [];

        foreach ($chain as $member) {
            $loading[] = $member;

            if (!$member->parentStylesheets) {
                break;
            }
        }

        // Nothing left out: the parents' stylesheets come along
        if ($loading === $chain) {
            return [];
        }

        $css = '';

        foreach ($loading as $member) {
            $css .= $this->stylesheets($member->path.\DIRECTORY_SEPARATOR.'assets');
        }

        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        $missing = array_keys(array_filter(self::REQUIRED, static fn (string $pattern): bool => 1 !== preg_match($pattern, $css)));

        if ([] === $missing) {
            return [];
        }

        return [ThemeProblem::warning(\sprintf('The theme leaves out its parents\' stylesheets ("parent_stylesheets": false), and its own stylesheets have no rule for %s, which the templates it inherits print. Add one for each, e.g. "[hidden] { display: none !important; }". See "Assets" in docs/themes.md.', implode(', ', $missing)))];
    }

    /**
     * The theme, then its parents, as far as they're installed.
     *
     * @return list<ExtensionManifest>
     */
    private function chain(string $id): array
    {
        $themes = $this->installed->themes();
        $chain = [];

        while (null !== $id && isset($themes[$id]) && !isset($chain[$id])) {
            $chain[$id] = $themes[$id];
            $id = $themes[$id]->parent;
        }

        return array_values($chain);
    }

    private function stylesheets(string $directory): string
    {
        if (!is_dir($directory)) {
            return '';
        }

        $css = '';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && 'css' === strtolower($file->getExtension())) {
                $css .= file_get_contents($file->getPathname())."\n";
            }
        }

        return $css;
    }
}
