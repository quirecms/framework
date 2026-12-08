<?php

declare(strict_types=1);

namespace Quire\Extension\Boot;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Quire\Database\DatabaseSchema;
use Quire\Extension\SiteRequirements;
use Quire\Extension\State\DatabaseExtensionStateStore;
use Quire\Theme\Themes;
use Symfony\Component\Clock\Clock;

/**
 * Reads the inputs a build is made for: the enabled extensions, the active theme and the content types
 * applied in the admin. The service container is built from them, and its hash is checked against them
 * at runtime to notice a stale build.
 *
 * read() connects with DATABASE_URL directly: the container doesn't exist yet while it is built. When the
 * database can't be reached (e.g. while a Docker image is built), the state is reported as unavailable
 * and the container is built without extensions; the container is rebuilt once the database is up.
 *
 * @internal
 */
final readonly class CompileTimeState
{
    public const string ENV_VAR = 'DATABASE_URL';

    /**
     * @param list<string> $enabledIds      Sorted
     * @param string|null  $activeTheme     ID of the active theme; null for none
     * @param string|null  $schemaRevision  The admin's applied schema revision; null for none
     * @param list<mixed>  $schemaDocuments Its documents, unchecked
     */
    private function __construct(
        public array $enabledIds,
        public ?string $activeTheme,
        public bool $available,
        public ?string $schemaRevision = null,
        public array $schemaDocuments = [],
    ) {
    }

    /**
     * @param list<string> $required The site's requirements ({@see SiteRequirements}): enabled whatever is
     *                               stored, also when the database can't be reached
     */
    public static function read(array $required = []): self
    {
        $url = $_SERVER[self::ENV_VAR] ?? $_ENV[self::ENV_VAR] ?? getenv(self::ENV_VAR);

        if (!\is_string($url) || '' === $url) {
            return new self($required, null, false);
        }

        try {
            $parser = new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql', 'pgsql' => 'pdo_pgsql']);
            $connection = DriverManager::getConnection($parser->parse($url));

            try {
                return self::in($connection, $required);
            } finally {
                $connection->close();
            }
        } catch (\Throwable) {
            return new self($required, null, false);
        }
    }

    /**
     * Reads every input of the build from an open connection. The build and the check for a stale build
     * both read them here, so the two can't disagree. Throws when the database can't be read.
     */
    /**
     * @param list<string> $required The site's requirements ({@see SiteRequirements})
     */
    public static function in(Connection $connection, array $required = []): self
    {
        // Only read: no time is written, Symfony's global clock will do.
        $enabledIds = SiteRequirements::with(new DatabaseExtensionStateStore($connection, new Clock())->enabledIds(), $required);
        [$revision, $documents] = self::schemaHeadIn($connection);

        return new self($enabledIds, self::activeThemeIn($connection), true, $revision, $documents);
    }

    /**
     * The active theme as stored in the database: the "theme.active" setting, or its default.
     */
    public static function activeThemeIn(Connection $connection): ?string
    {
        $row = $connection->fetchAssociative(\sprintf("SELECT value #>> '{}' AS theme FROM %s.setting WHERE name = ?", DatabaseSchema::NAME), [Themes::SETTING]);

        if (false === $row) {
            return Themes::DEFAULT;
        }

        return \is_string($row['theme']) && '' !== $row['theme'] ? $row['theme'] : null;
    }

    /**
     * The admin's applied schema revision and its documents, or none: before the migration that adds the
     * tables has run, or when nothing was changed in the admin.
     *
     * @return array{?string, list<mixed>}
     */
    public static function schemaHeadIn(Connection $connection): array
    {
        if (false === $connection->fetchOne("SELECT to_regclass('quire.schema_head') IS NOT NULL")) {
            return [null, []];
        }

        $row = $connection->fetchAssociative(\sprintf('SELECT r.id, r.documents FROM %1$s.schema_head h JOIN %1$s.schema_revision r ON r.id = h.revision_id', DatabaseSchema::NAME));

        if (false === $row || !\is_string($row['id']) || !\is_string($row['documents'])) {
            return [null, []];
        }

        $documents = json_decode($row['documents'], true);

        return [$row['id'], \is_array($documents) && array_is_list($documents) ? $documents : []];
    }

    /**
     * Fingerprint of this state, to detect changes.
     */
    public function hash(): string
    {
        if (!$this->available) {
            return 'unavailable';
        }

        // Deployed builds carry this hash: the same state must keep giving the same value.
        return hash('xxh128', implode(',', $this->enabledIds).'|'.$this->activeTheme.(null === $this->schemaRevision ? '' : '|'.$this->schemaRevision));
    }
}
