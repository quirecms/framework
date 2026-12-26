<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

use Doctrine\DBAL\Connection;
use Quire\Content\ContentFiles;

/**
 * Finds files of the library for a list: by name and alt text, by kind, those nothing uses, and the trash.
 *
 * @internal
 */
final readonly class LibraryList
{
    public const int PER_PAGE = 48;

    public function __construct(
        private Connection $connection,
        private LibraryFiles $files,
        private ContentFiles $uses,
    ) {
    }

    /**
     * @param list<string>|null $types  Only files of these types, e.g. what a field accepts; null for all
     * @param string|null       $except A file to leave out, e.g. the one to replace
     */
    public function page(LibraryFilter $filter, string $search = '', int $page = 1, ?array $types = null, ?string $except = null, int $perPage = self::PER_PAGE): LibraryPage
    {
        [$where, $parameters] = $this->where($filter, $search, $types, $except);

        if (LibraryFilter::Unused === $filter) {
            // What uses a file is core's to say, so it's asked about all that match
            $ids = $this->uses->unused($this->ids($where, $parameters));
            $total = \count($ids);
            [$page, $pages] = self::within($page, $total, $perPage);
            $ids = \array_slice($ids, ($page - 1) * $perPage, $perPage);
        } else {
            $count = $this->connection->fetchOne('SELECT count(*) FROM quire.media_file f JOIN quire.storage_object o ON o.id = f.object_id WHERE '.$where, $parameters);
            $total = is_numeric($count) ? (int) $count : 0;
            [$page, $pages] = self::within($page, $total, $perPage);
            $ids = $this->ids($where, $parameters, \sprintf(' LIMIT %d OFFSET %d', $perPage, ($page - 1) * $perPage));
        }

        $found = $this->files->findMany($ids);
        $files = [];

        foreach ($ids as $id) {
            if (isset($found[$id])) {
                $files[$id] = $found[$id];
            }
        }

        return new LibraryPage($files, $total, $page, $pages);
    }

    /**
     * How many files there are, in one query. Not how many are unused, which takes reading all content.
     *
     * @return array{all: int, images: int, pdfs: int, trash: int}
     */
    public function counts(): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT count(*) FILTER (WHERE f.trashed_at IS NULL) AS "all",
                    count(*) FILTER (WHERE f.trashed_at IS NULL AND o.mime_type LIKE \'image/%\') AS images,
                    count(*) FILTER (WHERE f.trashed_at IS NULL AND o.mime_type = \'application/pdf\') AS pdfs,
                    count(*) FILTER (WHERE f.trashed_at IS NOT NULL) AS trash
             FROM quire.media_file f JOIN quire.storage_object o ON o.id = f.object_id',
        );
        $count = static fn (string $name): int => \is_array($row) && is_numeric($row[$name] ?? null) ? (int) $row[$name] : 0;

        return ['all' => $count('all'), 'images' => $count('images'), 'pdfs' => $count('pdfs'), 'trash' => $count('trash')];
    }

    /**
     * Files with exactly this name, not in the trash; a few, as more than one isn't an answer.
     *
     * @param list<string> $types
     *
     * @return list<LibraryFile>
     */
    public function named(string $name, array $types): array
    {
        $ids = array_filter($this->connection->fetchFirstColumn(
            'SELECT f.object_id FROM quire.media_file f JOIN quire.storage_object o ON o.id = f.object_id
             WHERE f.trashed_at IS NULL AND lower(f.name) = lower(?) AND o.mime_type = ANY(CAST(? AS text[])) ORDER BY f.added_at DESC, f.object_id DESC LIMIT 3',
            [$name, '{'.implode(',', $types).'}'],
        ), \is_string(...));

        return array_values($this->files->findMany(array_values($ids)));
    }

    /**
     * @param list<string>|null $types
     *
     * @return array{string, array<string, string>}
     */
    private function where(LibraryFilter $filter, string $search, ?array $types, ?string $except): array
    {
        $where = [LibraryFilter::Trash === $filter ? 'f.trashed_at IS NOT NULL' : 'f.trashed_at IS NULL'];
        $parameters = [];

        if (LibraryFilter::Images === $filter) {
            $where[] = 'o.mime_type LIKE \'image/%\'';
        } elseif (LibraryFilter::Pdfs === $filter) {
            $where[] = 'o.mime_type = \'application/pdf\'';
        }

        // Every word, in the name or in an alt text
        $words = preg_split('/\s+/u', trim($search), flags: \PREG_SPLIT_NO_EMPTY);

        foreach (\array_slice(false === $words ? [] : $words, 0, 10) as $i => $word) {
            $where[] = \sprintf('(f.name ILIKE :word%1$d OR EXISTS (SELECT 1 FROM jsonb_each_text(f.alt) a WHERE a.value ILIKE :word%1$d))', $i);
            $parameters['word'.$i] = '%'.addcslashes(mb_substr($word, 0, 100), '%_\\').'%';
        }

        if (null !== $types) {
            $where[] = 'o.mime_type = ANY(CAST(:types AS text[]))';
            $parameters['types'] = '{'.implode(',', $types).'}';
        }

        if (null !== $except) {
            $where[] = 'f.object_id <> CAST(:except AS uuid)';
            $parameters['except'] = $except;
        }

        return [implode(' AND ', $where), $parameters];
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return list<string>
     */
    private function ids(string $where, array $parameters, string $limit = ''): array
    {
        return array_values(array_filter($this->connection->fetchFirstColumn('SELECT f.object_id FROM quire.media_file f JOIN quire.storage_object o ON o.id = f.object_id WHERE '.$where.' ORDER BY f.added_at DESC, f.object_id DESC'.$limit, $parameters), \is_string(...)));
    }

    /**
     * @return array{int<1, max>, int<1, max>} The page, within how many there are
     */
    private static function within(int $page, int $total, int $perPage): array
    {
        $pages = max(1, (int) ceil($total / $perPage));

        return [max(1, min($page, $pages)), $pages];
    }
}
