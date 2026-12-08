<?php

declare(strict_types=1);

namespace Quire\Formatter\Internal;

use Quire\Formatter\FormatContext;
use Quire\Formatter\Shortcode;

/**
 * Finds shortcodes with a body in the source, each on lines of its own:
 *
 *     [[tiles columns=2]]
 *     - First
 *     - Second
 *     [[/tiles]]
 *
 * and puts a placeholder in a paragraph of its own instead, so the output replaces the paragraph. The body
 * stays source: the shortcode renders it, as a block of the same format ({@see FormatContext::renderBody()}).
 *
 * One pass over the lines, then one over what was found, so any text takes time in proportion to its length:
 * text is written by authors and imported from elsewhere. In fenced code nothing counts. Opening and
 * closing lines of a name pair as brackets do, so a shortcode can hold another of its name; an opening line
 * that doesn't pair is an ordinary shortcode without a body, and a closing line that doesn't stays as
 * written. A body longer than {@see MAX_BODY} bytes isn't one either.
 *
 * @internal
 */
final class ShortcodeBlocks
{
    public const int MAX_BODY = 65_536;

    private const string OPEN = '/^ {0,3}('.ShortcodeSyntax::PATTERN.')[ \t]*$/';

    private const string CLOSE = '/^ {0,3}\[\[\/([a-z][a-z0-9_-]*)\]\][ \t]*$/';

    private const string FENCE = '/^ {0,3}(`{3,}|~{3,})/';

    public static function extract(string $source, FormatContext $context): string
    {
        if (!str_contains($source, '[[/')) {
            return $source;
        }

        $lines = explode("\n", $source);
        // Opening and closing lines outside fenced code: [line, name, opening?]
        $marks = [];
        $fence = null;

        foreach ($lines as $number => $line) {
            if (1 === preg_match(self::FENCE, $line, $match)) {
                if (null === $fence) {
                    $fence = $match[1];
                } elseif ($match[1][0] === $fence[0] && \strlen($match[1]) >= \strlen($fence) && '' === trim(substr(ltrim($line), \strlen($match[1])))) {
                    $fence = null;
                }

                continue;
            }

            if (null !== $fence || !str_contains($line, '[[')) {
                continue;
            }

            if (1 === preg_match(self::CLOSE, $line, $match)) {
                $marks[] = [$number, $match[1], false];
            } elseif (1 === preg_match(self::OPEN, $line, $match)) {
                $marks[] = [$number, ShortcodeSyntax::parse($match[1])->name, true];
            }
        }

        // Each closing line closes the latest opening line of its name that's still open, as brackets do.
        $pairs = [];
        $open = [];

        foreach ($marks as [$line, $name, $opening]) {
            if ($opening) {
                $open[$name][] = $line;
            } elseif ([] !== ($open[$name] ?? [])) {
                $pairs[array_pop($open[$name])] = $line;
            }
        }

        // The outermost pairs, in order: the others are in their bodies, which the shortcodes render.
        $blocks = [];
        $end = -1;

        // Where each line starts, so a body's length is known without making it: making each one that's too
        // long would cost the text's length each time.
        $starts = [0];

        foreach ($lines as $number => $line) {
            $starts[$number + 1] = $starts[$number] + \strlen($line) + 1;
        }

        foreach ($marks as [$line, , $opening]) {
            if (!$opening || !isset($pairs[$line]) || $line <= $end) {
                continue;
            }

            $close = $pairs[$line];

            if ($starts[$close] - $starts[$line + 1] - 1 <= self::MAX_BODY) {
                $blocks[$line] = [$close, implode("\n", \array_slice($lines, $line + 1, $close - $line - 1))];
                $end = $close;
            }
        }

        if ([] === $blocks) {
            return $source;
        }

        $out = [];
        $number = 0;
        $count = \count($lines);

        while ($number < $count) {
            if (!isset($blocks[$number])) {
                $out[] = $lines[$number++];

                continue;
            }

            [$closeLine, $body] = $blocks[$number];
            $opening = trim($lines[$number]);
            $parsed = ShortcodeSyntax::parse($opening);
            $written = implode("\n", \array_slice($lines, $number, $closeLine - $number + 1));
            $placeholder = $context->placeholder(new Shortcode($parsed->name, $parsed->attributes, $written, $body));

            if (null === $placeholder) {
                // Not allowed here, or no extension provides it: as written.
                $out[] = $lines[$number++];

                continue;
            }
            $out[] = '';
            $out[] = $placeholder;
            $out[] = '';
            $number = $closeLine + 1;
        }

        return implode("\n", $out);
    }
}
