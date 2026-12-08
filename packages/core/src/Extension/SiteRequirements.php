<?php

declare(strict_types=1);

namespace Quire\Extension;

use Quire\Extension\Exception\InvalidManifestException;

/**
 * The extensions a site requires, in "extra.quire.requires" of its own composer.json:
 *
 *     "extra": { "quire": { "requires": ["quire-media", "quire-forms"] } }
 *
 * They're enabled wherever the enabled extensions are read (the build, the admin, the commands), so the
 * site's extend.php can use what they provide from its first start, before anything is in the database,
 * and they can't be disabled while the site lists them.
 *
 * @internal
 */
final readonly class SiteRequirements
{
    /** Parameter: the site's requirements, read when the container is built */
    public const string PARAMETER = 'quire.extensions.site_requires';

    /**
     * @return list<string> Sorted
     *
     * @throws InvalidManifestException When the list isn't a list of extension IDs
     */
    public static function read(string $projectDir): array
    {
        $file = $projectDir.'/composer.json';

        if (!is_file($file)) {
            return [];
        }

        $composer = json_decode((string) file_get_contents($file), true);
        $requires = \is_array($composer) && \is_array($composer['extra'] ?? null) && \is_array($composer['extra']['quire'] ?? null)
            ? $composer['extra']['quire']['requires'] ?? []
            : [];

        if (!\is_array($requires) || !array_is_list($requires)) {
            throw InvalidManifestException::forPackage('the site', '"extra.quire.requires" must be a list of extension IDs, e.g. ["quire-media"].');
        }

        $ids = [];

        foreach ($requires as $id) {
            if (!\is_string($id) || 1 !== preg_match(ManifestParser::ID_PATTERN, $id)) {
                throw InvalidManifestException::forPackage('the site', \sprintf('"extra.quire.requires" contains %s, which is not a valid extension ID. Use IDs like "quire-media", not package names like "quire/media".', json_encode($id)));
            }

            $ids[] = $id;
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /**
     * The site's requirements with the extensions they require in turn, as enabling them would.
     *
     * @param list<string> $required
     *
     * @return list<string> Sorted
     *
     * @throws \LogicException When one of them isn't installed, naming it
     */
    public static function withTheirRequirements(array $required, InstalledExtensions $installed): array
    {
        $ids = [];
        $missing = [];
        $queue = $required;

        while ([] !== $queue) {
            $id = array_shift($queue);

            if (isset($ids[$id]) || isset($missing[$id])) {
                continue;
            }

            if (!$installed->has($id)) {
                $missing[$id] = true;

                continue;
            }

            $ids[$id] = true;
            array_push($queue, ...$installed->get($id)->requires);
        }

        // Without them the site's extend.php can't be built, and the site can't run half-built.
        if ([] !== $missing) {
            $names = array_keys($missing);

            throw new \LogicException(\sprintf('The site requires %s ("extra.quire.requires" in its composer.json, or an extension it lists requires it), but %s. Install the package with Composer, or remove the ID from that list.', implode(', ', array_map(static fn (string $id): string => '"'.$id.'"', $names)), 1 === \count($names) ? 'it isn\'t installed' : 'they aren\'t installed'));
        }

        $ids = array_keys($ids);
        sort($ids);

        return $ids;
    }

    /**
     * The enabled extensions with the site's requirements added.
     *
     * @param list<string> $enabledIds
     * @param list<string> $required
     *
     * @return list<string> Sorted
     */
    public static function with(array $enabledIds, array $required): array
    {
        $ids = array_values(array_unique([...$enabledIds, ...$required]));
        sort($ids);

        return $ids;
    }
}
