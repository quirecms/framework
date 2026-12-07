<?php

declare(strict_types=1);

namespace Quire\Schema;

/**
 * Stable IDs of what code declares, e.g. a content type's fields: the same on every build without anyone
 * writing them, and the same wherever the declaration lives (the site's extend.php or an extension), so
 * moving a type into an extension keeps its identity. A name changed without saying what it was before
 * reads as one element removed and another added.
 *
 * Elements made in the admin keep the IDs their documents give them.
 *
 * @internal
 */
final class SchemaIds
{
    /**
     * UUIDv5 namespace of Quire's schema elements. Never change it, nor how names are joined: stored IDs
     * depend on both, and a test holds one ID to what other UUIDv5 implementations make.
     */
    private const string NAMESPACE = '8f1d6c52-3e0b-4f7a-9c41-6b2a0d9e5f13';

    /**
     * The ID of a document's field, e.g. ("content-type", "event", "venue").
     */
    public static function field(string $kind, string $document, string $field): string
    {
        return self::v5($kind."\0".$document."\0".$field);
    }

    public static function isValid(string $id): bool
    {
        return 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id);
    }

    /**
     * RFC 9562 version 5: SHA-1 of the namespace's bytes and the name.
     */
    private static function v5(string $name): string
    {
        $hash = sha1(hex2bin(str_replace('-', '', self::NAMESPACE)).$name);
        $hash[12] = '5';
        $hash[16] = dechex(hexdec($hash[16]) & 0x3 | 0x8);

        return \sprintf('%s-%s-%s-%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20, 12));
    }

    private function __construct()
    {
    }
}
