<?php

declare(strict_types=1);

namespace App\Tests\Packages;

use PHPUnit\Framework\TestCase;

/**
 * quire/site brings what a site runs on, so a site's composer.json names only Quire's packages and an
 * update of Quire is all its owner does. That holds while it caps every Symfony package at the minor
 * version Quire is tested with (this repository's composer.lock), and the application names none itself.
 */
final class SitePackageTest extends TestCase
{
    private const string ROOT = __DIR__.'/../..';

    public function testSymfonyStaysOnTheMinorVersionQuireIsTestedWith(): void
    {
        $symfony = $this->symfony();
        $minor = $this->minor($symfony['symfony/framework-bundle'] ?? '');
        [$major, $number] = explode('.', $minor);

        // Those of its own numbers (Flex, the contracts, the polyfills) follow no Symfony version.
        $capped = array_filter($symfony, static fn (string $version): bool => str_starts_with($version, 'v'.$major.'.'));
        self::assertSame([], array_filter($capped, fn (string $version): bool => $this->minor($version) !== $minor), 'composer.lock has one minor version of Symfony.');

        $names = array_keys($capped);
        sort($names);
        $site = $this->json('packages/site/composer.json');

        self::assertSame(array_fill_keys($names, '>='.$major.'.'.((int) $number + 1)), $site['conflict'] ?? null, 'packages/site/composer.json must cap each Symfony package of composer.lock, in order: without one, a site could get a version Quire isn\'t tested with.');
        self::assertIsArray($site['require'] ?? null);

        foreach (array_intersect_key($site['require'], $capped) as $package => $constraint) {
            self::assertSame('^'.$minor, $constraint, $package);
        }
    }

    public function testTheApplicationNamesOnlyQuiresPackages(): void
    {
        $application = $this->json('composer.json');
        self::assertIsArray($application['require'] ?? null);

        self::assertSame([], array_values(array_filter(array_keys($application['require']), static fn (int|string $package): bool => !str_starts_with((string) $package, 'quire/'))), 'New sites start from it: what Quire runs on belongs in packages/site/composer.json, or updating Quire can\'t move it.');
        self::assertArrayHasKey('quire/site', $application['require']);
        self::assertIsArray($application['extra'] ?? null);
        self::assertIsArray($application['extra']['symfony'] ?? null);
        self::assertArrayNotHasKey('require', $application['extra']['symfony'], 'It would hold Symfony back in every update.');
    }

    private function minor(string $version): string
    {
        self::assertSame(1, preg_match('/^v(\d+\.\d+)\./', $version, $match), $version);

        return $match[1];
    }

    /**
     * @return array<string, string> Symfony's packages in composer.lock, with their versions
     */
    private function symfony(): array
    {
        $lock = $this->json('composer.lock');
        $symfony = [];

        foreach (['packages', 'packages-dev'] as $list) {
            self::assertIsArray($lock[$list] ?? null);

            foreach ($lock[$list] as $package) {
                self::assertIsArray($package);
                self::assertIsString($package['name'] ?? null);
                self::assertIsString($package['version'] ?? null);

                if (str_starts_with($package['name'], 'symfony/')) {
                    $symfony[$package['name']] = $package['version'];
                }
            }
        }

        return $symfony;
    }

    /**
     * @return array<mixed>
     */
    private function json(string $path): array
    {
        $data = json_decode((string) file_get_contents(self::ROOT.'/'.$path), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
