<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\Content\Field\AbstractFieldType;
use Quire\Content\Field\FieldTypeInterface;
use Quire\Content\Field\HoldsStorageObjectsInterface;
use Quire\Media\FileField;
use Symfony\Component\Finder\Finder;

/**
 * A field type that works with stored files says which ones a value uses. Otherwise Quire doesn't know that
 * an item uses the file: it could be deleted from the library, and collected, while the item shows it.
 *
 * It goes by what a type's code names. A type that keeps the IDs of files without naming stored objects or
 * uploads anywhere isn't found.
 */
final class FileFieldsTest extends TestCase
{
    #[DataProvider('fieldTypes')]
    public function testAFieldTypeOfStoredFilesSaysWhichOnesItHolds(string $class, string $code): void
    {
        self::assertTrue(is_a($class, HoldsStorageObjectsInterface::class, true) || 1 !== preg_match('/StoredObject|ObjectStore|StorageObject|storage_object|Uploads?\b/', $code), $class.' works with stored files, so it implements HoldsStorageObjectsInterface.');
    }

    public function testTheFileFieldIsAmongThem(): void
    {
        self::assertContains(FileField::class, array_column(iterator_to_array(self::fieldTypes()), 0));
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function fieldTypes(): iterable
    {
        foreach (new Finder()->files()->in(\dirname(__DIR__, 2).'/packages/*/src')->name('*.php')->contains('/^(?:final |readonly |abstract )*class /m') as $file) {
            $code = $file->getContents();

            if (1 !== preg_match('/^namespace (.+);$/m', $code, $namespace) || 1 !== preg_match('/^(?:final |readonly )*class \w+.*(?:FieldType|FieldTypeInterface|HoldsStorageObjectsInterface|ReplacesStorageObjectsInterface)\b/m', $code)) {
                continue;
            }

            $class = $namespace[1].'\\'.$file->getBasename('.php');

            if (class_exists($class) && AbstractFieldType::class !== $class && is_a($class, FieldTypeInterface::class, true)) {
                yield $class => [$class, $code];
            }
        }
    }
}
