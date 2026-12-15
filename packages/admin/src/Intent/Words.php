<?php

declare(strict_types=1);

namespace Quire\Admin\Intent;

/**
 * Whether what someone typed names a thing: its label or one of its other words, compared word by word without
 * the words around a question ("how do I hide my site from google" names "hide my site from google"), and as
 * they type ("time" names "Time zone").
 *
 * @internal
 */
final class Words
{
    /** Words that say nothing about what's named, in English and German */
    private const array FILLERS = [
        'a', 'an', 'and', 'at', 'can', 'could', 'do', 'does', 'find', 'for', 'from', 'get', 'how', 'i', 'in', 'is', 'it', 'its', 'me', 'my', 'of', 'on', 'or', 'our', 'please', 'show', 'the', 'to', 'want', 'what', 'where', 'which', 'with', 'would', 'you', 'your',
        'auf', 'bitte', 'das', 'den', 'der', 'die', 'ein', 'eine', 'für', 'ich', 'im', 'ist', 'kann', 'mein', 'meine', 'meinen', 'von', 'was', 'wie', 'wo', 'zu',
    ];

    /** The name is the words */
    public const int SAME = 3;

    /** All the name's words are among them, e.g. in a question */
    public const int IN_THEM = 2;

    /** Each word starts one of the name's, as while typing */
    public const int STARTS = 1;

    /**
     * How well the words name it, one of the constants, or 0 when they don't.
     */
    public static function score(string $name, string $typed): int
    {
        $named = self::of($name);
        $words = self::of($typed);

        return match (true) {
            [] === $named || [] === $words => 0,
            $named === $words => self::SAME,
            [] === array_diff($named, $words) => self::IN_THEM,
            array_all($words, static fn (string $word): bool => array_any($named, static fn (string $part): bool => str_starts_with($part, $word))) => self::STARTS,
            default => 0,
        };
    }

    /**
     * The best score among a thing's names.
     *
     * @param iterable<string> $names
     */
    public static function best(iterable $names, string $typed): int
    {
        $best = 0;

        foreach ($names as $name) {
            $best = max($best, self::score($name, $typed));
        }

        return $best;
    }

    /**
     * The words that say what's meant, lowercase, without fillers.
     *
     * @return list<string>
     */
    public static function of(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), flags: \PREG_SPLIT_NO_EMPTY);

        return array_values(array_diff(false === $words ? [] : $words, self::FILLERS));
    }
}
