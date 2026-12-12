<?php

declare(strict_types=1);

namespace App\Tests\Packages;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Quire ships the npm packages that its own packages list, so a site is built without the CDN: the list,
 * lock.json and the files must agree. .github/importmap.php writes them.
 */
final class ShippedPackagesTest extends TestCase
{
    private const string PACKAGES = __DIR__.'/../../packages';

    public function testEveryListedPackageIsShippedInItsVersion(): void
    {
        $listed = 0;

        foreach ($this->glob('*/composer.json') as $file) {
            $composer = $this->json($file);
            $extra = \is_array($composer['extra'] ?? null) ? $composer['extra'] : [];
            $list = \is_array($extra['quire'] ?? null) ? $extra['quire']['importmap'] ?? [] : [];
            self::assertIsArray($list);

            if ([] === $list) {
                continue;
            }

            $versions = array_map(static fn (array $entry): mixed => $entry['version'] ?? null, $this->lock(\dirname($file).'/importmap/lock.json'));
            ksort($list);
            self::assertSame($list, $versions, \sprintf('%s: run "php .github/importmap.php" and review what it changes.', basename(\dirname($file))));
            $listed += \count($list);
        }

        self::assertGreaterThan(0, $listed);
    }

    public function testTheFilesAreThoseOfTheLockWithTheirLicenses(): void
    {
        foreach ($this->locks() as $directory => $lock) {
            $expected = ['lock.json'];

            foreach ($lock as $name => $entry) {
                self::assertIsString($entry['file'] ?? null);
                self::assertIsString($entry['license'] ?? null);
                self::assertSame($entry['sha256'] ?? null, hash_file('sha256', $directory.'/'.$entry['file']), $name);
                self::assertStringContainsString('Permission is hereby granted, free of charge', (string) file_get_contents($directory.'/'.$entry['license']), $name);
                $expected[] = $entry['file'];
                $expected[] = $entry['license'];
            }

            $files = array_map(static fn (\SplFileInfo $file): string => substr($file->getPathname(), \strlen($directory) + 1), iterator_to_array(new Finder()->files()->ignoreDotFiles(false)->in($directory), false));
            $expected = array_values(array_unique($expected));
            sort($files);
            sort($expected);
            self::assertSame($expected, $files, 'No other files.');
        }
    }

    public function testNoTwoPackagesShipOneVersionWithOtherBytes(): void
    {
        $shipped = [];

        foreach ($this->locks() as $directory => $lock) {
            foreach ($lock as $name => $entry) {
                self::assertIsString($entry['version'] ?? null);
                $key = $name.'@'.$entry['version'];
                self::assertSame($shipped[$key] ?? $entry['sha256'] ?? null, $entry['sha256'] ?? null, \sprintf('%s of %s: another package ships other bytes.', $key, $directory));
                $shipped[$key] = $entry['sha256'] ?? null;
            }
        }

        self::assertNotSame([], $shipped);
    }

    /**
     * @return array<string, array<string, array<mixed>>> By folder
     */
    private function locks(): array
    {
        $locks = [];

        foreach ($this->glob('*/importmap/lock.json') as $file) {
            $locks[\dirname($file)] = $this->lock($file);
        }

        return $locks;
    }

    /**
     * @return list<string>
     */
    private function glob(string $pattern): array
    {
        $files = glob(self::PACKAGES.'/'.$pattern);
        self::assertIsArray($files);

        return $files;
    }

    /**
     * @return array<string, array<mixed>>
     */
    private function lock(string $file): array
    {
        $lock = [];

        foreach ($this->json($file) as $name => $entry) {
            self::assertIsString($name);
            self::assertIsArray($entry);
            $lock[$name] = $entry;
        }

        return $lock;
    }

    /**
     * @return array<mixed>
     */
    private function json(string $file): array
    {
        $json = json_decode((string) file_get_contents($file), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);

        return $json;
    }
}
