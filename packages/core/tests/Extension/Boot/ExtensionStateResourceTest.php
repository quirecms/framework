<?php

declare(strict_types=1);

namespace Quire\Tests\Extension\Boot;

use PHPUnit\Framework\TestCase;
use Quire\Extension\Boot\ExtensionStateResource;

final class ExtensionStateResourceTest extends TestCase
{
    public function testAResourceStoredByAnEarlierVersionIsStillRead(): void
    {
        // As Quire 0.6 serialized it into the cache's metadata: a hash, and nothing else.
        $class = ExtensionStateResource::class;
        $stored = \sprintf('O:%d:"%s":1:{s:%d:"%s";s:3:"abc";}', \strlen($class), $class, \strlen("\0{$class}\0hash"), "\0{$class}\0hash");
        $resource = unserialize($stored);

        self::assertInstanceOf(ExtensionStateResource::class, $resource);
        // Checked, not failed: the build is made again when it differs (the hash "abc" never matches).
        self::assertFalse($resource->isFresh(0));
    }

    public function testItKeepsTheRequirementsItWasMadeWith(): void
    {
        $resource = unserialize(serialize(new ExtensionStateResource('abc', ['quire-media'])));

        self::assertInstanceOf(ExtensionStateResource::class, $resource);
        self::assertSame(['quire-media'], new \ReflectionProperty(ExtensionStateResource::class, 'required')->getValue($resource));
    }
}
