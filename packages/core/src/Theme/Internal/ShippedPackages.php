<?php

declare(strict_types=1);

namespace Quire\Theme\Internal;

use Quire\Extension\ExtensionManifest;
use Quire\Extension\InstalledExtensions;
use Symfony\Component\AssetMapper\Exception\RuntimeException;
use Symfony\Component\AssetMapper\ImportMap\ImportMapEntry;
use Symfony\Component\AssetMapper\ImportMap\Resolver\PackageResolverInterface;

/**
 * Gives importmap:install the npm packages that Quire's own packages ship, with their checksums, instead of
 * downloading them: a site is built without the CDN, which could otherwise change the admin's code.
 * "importmap/lock.json" in the package lists them (.github/importmap.php writes it). Any other package, or
 * another version, is downloaded.
 *
 * This is core's, not the admin's: an image is built without a database, so without the services of the
 * extensions that are enabled in it, while the packages of every installed extension are installed.
 *
 * @internal
 */
final readonly class ShippedPackages implements PackageResolverInterface
{
    /**
     * Only packages of this Composer vendor may ship files. It's a security rule: an extension that's
     * installed but not enabled would otherwise replace the admin's JavaScript with its own, by shipping
     * the same package in the same version.
     */
    private const string VENDOR = 'quire';

    public function __construct(
        private PackageResolverInterface $inner,
        private InstalledExtensions $installed,
    ) {
    }

    public function resolvePackages(array $packagesToRequire): array
    {
        return $this->inner->resolvePackages($packagesToRequire);
    }

    /**
     * @param array<string, ImportMapEntry> $importMapEntries
     *
     * @return array<string, array{content: string, dependencies: string[], extraFiles: array<string, string>}>
     */
    public function downloadPackages(array $importMapEntries, ?callable $progressCallback = null): array
    {
        $shipped = $this->shipped();
        $contents = [];

        // Every one is checked before anything is downloaded or returned
        foreach ($importMapEntries as $key => $entry) {
            $file = $shipped[$entry->packageModuleSpecifier ?? ''] ?? null;

            if (null !== $file && $entry->useEsm && $entry->version === $file['version'] && $entry->type->value === $file['type']) {
                $contents[$key] = ['content' => $this->read($entry->importName, $file), 'dependencies' => $file['dependencies'], 'extraFiles' => []];
            }
        }

        $others = array_diff_key($importMapEntries, $contents);

        return [] === $others ? $contents : $contents + $this->inner->downloadPackages($others, $progressCallback);
    }

    /**
     * @return array<string, array{version: string, type: string, path: string, sha256: string, dependencies: list<string>}> By "package/path"
     */
    private function shipped(): array
    {
        $shipped = [];

        foreach ($this->installed->extensionsAndThemes() as $manifest) {
            if (self::VENDOR === explode('/', $manifest->packageName)[0] && is_file($manifest->path.'/importmap/lock.json')) {
                $shipped += $this->lock($manifest);
            }
        }

        return $shipped;
    }

    /**
     * @return array<string, array{version: string, type: string, path: string, sha256: string, dependencies: list<string>}>
     */
    private function lock(ExtensionManifest $manifest): array
    {
        $directory = $manifest->path.'/importmap';
        $lock = json_decode((string) file_get_contents($directory.'/lock.json'), true);
        $invalid = static fn (string $why): RuntimeException => new RuntimeException(\sprintf('"importmap/lock.json" of %s %s. Install the package again.', $manifest->packageName, $why));

        if (!\is_array($lock)) {
            throw $invalid('isn\'t valid JSON');
        }

        $files = [];

        foreach ($lock as $name => $entry) {
            if (!\is_string($name) || !\is_array($entry) || !\is_string($entry['version'] ?? null) || !\is_string($entry['type'] ?? null) || !\is_string($entry['file'] ?? null) || !\is_string($entry['sha256'] ?? null) || !\is_array($entry['dependencies'] ?? null)) {
                throw $invalid(\sprintf('has an incomplete entry, "%s"', $name));
            }

            if (1 !== preg_match('#^(?:@?[A-Za-z0-9_-][A-Za-z0-9._-]*/)*[A-Za-z0-9_-][A-Za-z0-9._-]*$#D', $entry['file'])) {
                throw $invalid(\sprintf('names a file outside its folder, "%s"', $entry['file']));
            }

            $files[$name] = [
                'version' => $entry['version'],
                'type' => $entry['type'],
                'path' => $directory.'/'.$entry['file'],
                'sha256' => $entry['sha256'],
                'dependencies' => array_values(array_filter($entry['dependencies'], is_string(...))),
            ];
        }

        return $files;
    }

    /**
     * @param array{path: string, sha256: string, ...} $file
     */
    private function read(string $name, array $file): string
    {
        $content = is_file($file['path']) ? file_get_contents($file['path']) : false;

        if (false === $content) {
            throw new RuntimeException(\sprintf('The file of the JavaScript package "%s" that Quire ships is missing: "%s". Install Quire\'s packages again.', $name, $file['path']));
        }

        if (!hash_equals($file['sha256'], hash('sha256', $content))) {
            throw new RuntimeException(\sprintf('The file of the JavaScript package "%s" that Quire ships was changed: "%s" doesn\'t match its checksum. Install Quire\'s packages again.', $name, $file['path']));
        }

        return $content;
    }
}
