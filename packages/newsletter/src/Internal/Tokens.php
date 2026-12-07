<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal;

/**
 * The newsletter's links' tokens: "selector.verifier", the selector finding the link, the verifier
 * kept only as a hash.
 *
 * @internal
 */
final class Tokens
{
    private function __construct()
    {
    }

    /**
     * @return array{string, string}|null Selector and verifier
     */
    public static function parse(string $token): ?array
    {
        return 1 === preg_match('/^([A-Za-z0-9_-]{22})\.([A-Za-z0-9_-]{43})$/D', $token, $parts) ? [$parts[1], $parts[2]] : null;
    }

    /**
     * @param int<1, max> $bytes
     */
    public static function random(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    public static function bytes(mixed $value): string
    {
        return \is_resource($value) ? (string) stream_get_contents($value) : (\is_string($value) ? $value : '');
    }
}
