<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * array_any(), array_all(), array_find() and array_find_key() call their callback with the value and its key.
 * A function of PHP's own refuses the second argument (is_scalar(...) throws), and another service's method
 * may take the key for something else (isGranted(...): for the subject). So neither is passed as it is:
 * write "static fn (mixed $value): bool => \is_scalar($value)".
 */
final class ArrayCallbacksTest extends TestCase
{
    private const string PASSED_AS_IT_IS = '/\barray_(?:any|all|find|find_key)\((?:[^;]*?),\s*(?:\\\\?[a-z_0-9]+|\$[^;,()]*->\w+)\(\.\.\.\)\s*,?\s*\)/';

    public function testNoCallbackGetsAKeyItDoesntExpect(): void
    {
        $found = [];
        $read = 0;

        foreach (new Finder()->files()->name('*.php')->in([__DIR__.'/../../packages', __DIR__.'/../../src'])->exclude(['tests', 'vendor']) as $file) {
            ++$read;

            if (1 === preg_match(self::PASSED_AS_IT_IS, $file->getContents(), $match)) {
                $found[] = $file->getRelativePathname().': '.$match[0];
            }
        }

        self::assertGreaterThan(100, $read);
        self::assertSame([], $found);
    }

    #[DataProvider('calls')]
    public function testItFindsTheCalls(bool $found, string $code): void
    {
        self::assertSame($found ? 1 : 0, preg_match(self::PASSED_AS_IT_IS, $code));
    }

    /**
     * @return iterable<array{bool, string}>
     */
    public static function calls(): iterable
    {
        yield [true, 'array_all($value, \is_scalar(...))'];
        yield [true, 'array_find($value, is_string(...))'];
        yield [true, "array_any(\n    \$this->abilities(\$type),\n    \$this->security->isGranted(...),\n)"];
        yield [false, 'array_all($value, static fn (mixed $part): bool => \is_scalar($part))'];
        yield [false, 'array_any($this->transports, self::sends(...))'];
        yield [false, 'array_map(\strval(...), $value)'];
    }
}
