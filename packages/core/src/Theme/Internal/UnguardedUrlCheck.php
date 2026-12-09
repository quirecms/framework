<?php

declare(strict_types=1);

namespace Quire\Theme\Internal;

use Quire\Theme\ThemeCheckInterface;
use Quire\Theme\ThemeProblem;

/**
 * Links that print quire_url() as it is: for an item without a page of its own it's null, and the link
 * becomes href="", which leads back to the page it's on. A link the same line guards first, e.g.
 * `{% if quire_url(item) %}<a href="{{ quire_url(item) }}">`, is fine; a guard on an earlier line isn't
 * seen, and is warned about all the same.
 *
 * @internal
 */
final readonly class UnguardedUrlCheck implements ThemeCheckInterface
{
    /** An href (or src, action) whose whole value is the call, with nothing after it that handles null */
    /** An "if" on quire_url() earlier on the line */
    private const string GUARD = '/\{%-?\s*(?:if|elseif)\b[^%]*quire_url\(/';

    private const string UNGUARDED = '/\b(?:href|src|action)\s*=\s*(["\'])\s*\{\{-?\s*quire_url\((?:[^()]|\((?:[^()])*\))*\)\s*-?\}\}\s*\1/';

    public function rendersTheme(): bool
    {
        return false;
    }

    public function check(string $theme, array $templates): array
    {
        $problems = [];

        foreach ($templates as $name => $file) {
            $source = (string) file_get_contents($file);

            if (preg_match_all(self::UNGUARDED, $source, $matches, \PREG_OFFSET_CAPTURE) < 1) {
                continue;
            }

            foreach ($matches[0] as [, $offset]) {
                $lineStart = strrpos(substr($source, 0, $offset), "\n");
                $before = substr($source, false === $lineStart ? 0 : $lineStart + 1, $offset - (false === $lineStart ? 0 : $lineStart + 1));

                if (1 === preg_match(self::GUARD, $before)) {
                    continue;
                }

                $problems[] = ThemeProblem::warning(\sprintf('%s line %d: links to quire_url() without checking it. Since Quire 0.7 it\'s null for an item without a page of its own, and the link would lead back to this page. Print the item unlinked then: {%% set url = quire_url(item) %%}{%% if url %%}<a href="{{ url }}">…</a>{%% else %%}…{%% endif %%}. See "Content without a page" in docs/themes.md.', $name, substr_count($source, "\n", 0, $offset) + 1));
            }
        }

        return $problems;
    }
}
