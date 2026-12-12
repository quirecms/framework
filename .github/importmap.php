<?php

/*
 * Downloads the npm packages that quire/admin lists ("extra.quire.importmap" in its composer.json) into
 * packages/admin/importmap/, with their licenses and lock.json (versions and checksums): Quire ships them, so
 * a site is built without the CDN. Run it after changing a version there, and review what it changed:
 *
 *   docker compose exec php php .github/importmap.php
 *
 * The files are what AssetMapper's importmap:install would download. tests/Packages/ShippedPackagesTest
 * checks that the list, the lock and the files agree, without the network: the CDN builds the files when
 * they're asked for, so the same version can have other bytes later.
 */

declare(strict_types=1);

use Symfony\Component\AssetMapper\ImportMap\ImportMapEntry;
use Symfony\Component\AssetMapper\ImportMap\ImportMapType;
use Symfony\Component\AssetMapper\ImportMap\Resolver\JsDelivrEsmResolver;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;

require __DIR__.'/../vendor/autoload.php';

// Where the license is, for packages whose npm package doesn't have the file (%s: the version)
const LICENSES = ['@hotwired/turbo' => 'https://raw.githubusercontent.com/hotwired/turbo/v%s/MIT-LICENSE'];

$package = __DIR__.'/../packages/admin';
$list = json_decode((string) file_get_contents($package.'/composer.json'), true, flags: \JSON_THROW_ON_ERROR)['extra']['quire']['importmap'];
$client = HttpClient::create();
$entries = [];

foreach ($list as $name => $version) {
    $entries[$name] = ImportMapEntry::createRemote($name, str_ends_with($name, '.css') ? ImportMapType::CSS : ImportMapType::JS, '', $version, $name, false);
}

$files = $lock = [];

foreach (new JsDelivrEsmResolver($client)->downloadPackages($entries) as $name => $download) {
    if ([] !== $download['extraFiles']) {
        throw new RuntimeException(sprintf('"%s" needs more files (%s), which lock.json can\'t list yet.', $name, implode(', ', array_keys($download['extraFiles']))));
    }

    $npm = $entries[$name]->getPackageName();
    $version = $list[$name];
    $license = $client->request('GET', sprintf('https://registry.npmjs.org/%s/%s', $npm, $version))->toArray()['license'] ?? null;

    if ('MIT' !== $license) {
        throw new RuntimeException(sprintf('The license of "%s" is %s, not MIT: check that Quire may ship it, and what it asks for.', $npm, json_encode($license)));
    }

    $urls = isset(LICENSES[$npm]) ? [sprintf(LICENSES[$npm], $version)] : array_map(static fn (string $file): string => sprintf('https://cdn.jsdelivr.net/npm/%s@%s/%s', $npm, $version, $file), ['LICENSE', 'LICENSE.md']);
    $text = null;

    foreach ($urls as $url) {
        $response = $client->request('GET', $url);

        if (200 === $response->getStatusCode()) {
            $text = $response->getContent();
            break;
        }
    }

    $file = ImportMapType::CSS === $entries[$name]->type ? $name : $name.'.js';
    $files[$file] = $download['content'];
    $files[$npm.'.LICENSE'] = $text ?? throw new RuntimeException(sprintf('The license file of "%s" wasn\'t found: add its address to LICENSES.', $npm));
    $lock[$name] = ['version' => $version, 'type' => $entries[$name]->type->value, 'file' => $file, 'sha256' => hash('sha256', $download['content']), 'license' => $npm.'.LICENSE', 'dependencies' => array_values(array_unique($download['dependencies']))];
}

ksort($lock);
$filesystem = new Filesystem();
$filesystem->remove($package.'/importmap');

foreach ($files as $file => $content) {
    $filesystem->dumpFile($package.'/importmap/'.$file, $content);
}

$filesystem->dumpFile($package.'/importmap/lock.json', json_encode($lock, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n");
echo count($lock), " packages in packages/admin/importmap\n";
