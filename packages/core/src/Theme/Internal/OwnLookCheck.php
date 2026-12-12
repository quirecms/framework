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
 * catch it, so the stylesheets that still load are read for a rule of each. The same goes for the card
 * that shows an item in lists, when it's a parent's: the admin shows it alone, so it's easy to miss.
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

    private const string CARD = 'content/_card.html.twig';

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

        $problems = [];

        if ([] !== $missing) {
            $problems[] = ThemeProblem::warning(\sprintf('The theme leaves out its parents\' stylesheets ("parent_stylesheets": false), and its own stylesheets have no rule for %s, which the templates it inherits print. Add one for each, e.g. "[hidden] { display: none !important; }". See "Assets" in docs/themes.md.', implode(', ', $missing)));
        }

        $from = $this->unstyledCard($chain, $loading, $css);

        if (null !== $from) {
            $problems[] = ThemeProblem::warning(\sprintf('The theme leaves out its parents\' stylesheets ("parent_stylesheets": false), but its lists and the admin\'s preview show items with the card it inherits from "%s", and its own stylesheets have no rule for it. Add a templates/%s of its own, or style the inherited one. See "Assets" in docs/themes.md.', $from, self::CARD));
        }

        return $problems;
    }

    /**
     * The parent whose card shows with none of its classes styled; null when the theme has its own, or styles it.
     *
     * @param list<ExtensionManifest> $chain
     * @param list<ExtensionManifest> $loading Those whose stylesheets load
     */
    private function unstyledCard(array $chain, array $loading, string $css): ?string
    {
        foreach ($chain as $member) {
            $card = $member->path.\DIRECTORY_SEPARATOR.'templates'.\DIRECTORY_SEPARATOR.self::CARD;

            if (!is_file($card)) {
                continue;
            }

            if (\in_array($member, $loading, true)) {
                return null;
            }

            preg_match_all('#class="([\w-]+)#', (string) file_get_contents($card), $classes);
            $classes = array_diff($classes[1], ['visually-hidden']);
            $styled = array_any($classes, static fn (string $class): bool => 1 === preg_match('#\.'.preg_quote($class, '#').'(?![\w-])#', $css));

            return [] === $classes || $styled ? null : $member->id;
        }

        return null;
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
