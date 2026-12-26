<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Quire\Action\CommandLine;
use Quire\Audit\AuditLog;
use Quire\Clock\Instant;
use Quire\Content\Content;
use Quire\Content\ContentFiles;
use Quire\Content\ContentFileWriter;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\File\FileUse;
use Quire\Content\File\NewFile;
use Quire\Content\File\ReplacedFile;
use Quire\Media\FileField;
use Quire\Media\Internal\Uploads;
use Quire\Media\Job\RecheckFileUses;
use Quire\Media\MediaSettings;
use Quire\Settings\Settings;
use Quire\Storage\ObjectStore;
use Quire\Storage\StoredObject;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Changes the library: adds files, describes them, moves them to the trash and back, deletes them for good,
 * and replaces one everywhere it's used. Who may is asked before (see Internal\Action).
 *
 * Every lock is taken in one order: changes to content, items, the library's rows by ID, stored objects. A
 * deletion locks the file's row, then looks for uses; a save locks the rows of the files it starts to use
 * (FileReferenceGuard). So of the two, the second waits for the first and sees what it did.
 *
 * @internal
 */
final readonly class Library
{
    public const string ABILITY = 'quire-media.library.manage';

    /** What the audit log's entries are about */
    public const string SUBJECT = 'media_file';

    private const int MAX_ALT = 1000;

    public function __construct(
        private Connection $connection,
        private LibraryFiles $files,
        private ContentFiles $uses,
        private ContentFileWriter $content,
        private ObjectStore $objects,
        private AuditLog $audit,
        private Settings $settings,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Adds the file of an item's field, or of the changes to one, as it's saved there: never a file named by
     * its ID alone. In a transaction of its own, after the save's: a save holds the stored object's row, which
     * comes after the library's.
     *
     * @param array<string, mixed> $fields The item's or the changes' fields, as saved
     *
     * @return LibraryFile The file, also when it was in the library already
     *
     * @throws LibraryRefusedException
     */
    public function addFromField(array $fields, FieldDefinition $field, ?string $actorId = null): LibraryFile
    {
        if (!LibraryRules::gives($field)) {
            throw new LibraryRefusedException('Files in “{field}” can\'t be added to the library: not everyone may see them.', ['field' => $field->label ?? $field->name]);
        }

        $value = $fields[$field->name] ?? null;
        $object = \is_array($value) && \is_string($value['id'] ?? null) ? $this->objects->find($value['id']) : null;

        if (!\is_array($value) || !$object instanceof StoredObject || $object->disk !== FileField::disk($field, $object->mimeType)) {
            throw new LibraryRefusedException('There\'s no file in “{field}”.', ['field' => $field->label ?? $field->name]);
        }

        return $this->add($object, \is_string($value['name'] ?? null) ? $value['name'] : 'file', \is_int($value['width'] ?? null) ? $value['width'] : null, \is_int($value['height'] ?? null) ? $value['height'] : null, $actorId);
    }

    /**
     * Adds a file that was uploaded to the library itself, as {@see Uploads::storeForLibrary()} returned it: who sent
     * it has it, so it needs no item to come from.
     *
     * @param array{id: string, name: string, type: string, size: int, width?: int, height?: int} $upload
     *
     * @return array{file: LibraryFile, new: bool} The file, also when it was in the library or its trash already
     */
    public function addUpload(array $upload, ?string $actorId = null): array
    {
        $object = $this->objects->find($upload['id']) ?? throw $this->unknown();
        $known = $this->files->find($object->id) instanceof LibraryFile;

        return ['file' => $this->add($object, $upload['name'], $upload['width'] ?? null, $upload['height'] ?? null, $actorId), 'new' => !$known];
    }

    /**
     * Adds images of items' fields, with one entry in the audit log for all of them.
     *
     * @param array<string, array<mixed>> $values The fields' values, by the image's ID
     *
     * @return int How many weren't in the library yet
     */
    public function addImages(array $values, ?string $actorId = null): int
    {
        return $this->connection->transactional(function () use ($values, $actorId): int {
            ksort($values);
            $added = [];
            $names = new FreeNames($this->connection);

            foreach ($values as $id => $value) {
                if ($this->insert($id, $names->of(\is_string($value['name'] ?? null) ? $value['name'] : 'file'), \is_int($value['width'] ?? null) ? $value['width'] : null, \is_int($value['height'] ?? null) ? $value['height'] : null, $actorId)) {
                    $added[] = $id;
                }
            }

            if ([] !== $added) {
                $this->audit->record('quire-media.files_added', self::SUBJECT, null, null, ['count' => \count($added), 'files' => $added], CommandLine::of('quire:media:add-existing', []));
            }

            return \count($added);
        });
    }

    /**
     * Changes the file's name, or what an image shows in some languages. Items that have no text of their
     * own show the library's, so they're checked again.
     *
     * @param array<string, ?string> $alt By language; null or an empty text removes it
     *
     * @throws LibraryRefusedException
     */
    public function describe(string $id, ?string $name = null, array $alt = []): LibraryFile
    {
        $after = $this->connection->transactional(function () use ($id, $name, $alt): LibraryFile {
            $file = $this->files->find($id, LibraryFiles::EXCLUSIVE) ?? throw $this->unknown();
            $texts = $file->alt;

            foreach ($alt as $locale => $text) {
                $text = trim($text ?? '');

                if (1 !== preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $locale)) {
                    throw new LibraryRefusedException('“{language}” isn\'t a language. Use a tag such as "en" or "pt-BR".', ['language' => $locale]);
                }

                if (null === $file->width && '' !== $text) {
                    throw new LibraryRefusedException('Only images have alt text.');
                }

                if (mb_strlen($text) > self::MAX_ALT) {
                    throw new LibraryRefusedException('The alt text can be at most {count} characters long.', ['count' => self::MAX_ALT]);
                }

                if ('' === $text) {
                    unset($texts[$locale]);
                } else {
                    $texts[$locale] = $text;
                }
            }

            ksort($texts);
            $name = null === $name ? $file->name : Uploads::fileName($name, pathinfo($file->name, \PATHINFO_EXTENSION));

            if ($name === $file->name && $texts === $file->alt) {
                return $file;
            }

            $this->connection->executeStatement(
                'UPDATE quire.media_file SET name = ?, alt = ? WHERE object_id = ?',
                [$name, json_encode((object) $texts, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), $id],
            );
            $after = $this->files->find($id) ?? throw $this->unknown();
            // Written while typing: one entry for a while of it
            $this->record('quire-media.file_described', $after, ['name' => $after->name, 'alt' => $after->alt], coalesce: true);

            return $after;
        });

        if ([] !== $alt) {
            $this->bus->dispatch(new RecheckFileUses($id));
        }

        return $after;
    }

    /**
     * Moves the file to the trash, unless something uses it.
     *
     * @throws LibraryRefusedException
     * @throws FileInUseException
     */
    public function trash(string $id, ?string $actorId = null): LibraryFile
    {
        return $this->connection->transactional(function () use ($id, $actorId): LibraryFile {
            $file = $this->files->find($id, LibraryFiles::EXCLUSIVE) ?? throw $this->unknown();

            if ($file->isTrashed()) {
                return $file;
            }

            $uses = $this->usesOf($file);

            if ([] !== $uses) {
                throw new FileInUseException($file, $uses);
            }

            $this->connection->executeStatement('UPDATE quire.media_file SET trashed_at = ?, trashed_by = ? WHERE object_id = ?', [$this->clock->now()->format(Instant::SQL), $actorId, $id]);
            $this->record('quire-media.file_trashed', $file, [], CommandLine::of('quire:media:trash', [$id]));

            return $this->files->find($id) ?? throw $this->unknown();
        });
    }

    /**
     * Brings the file back from the trash.
     *
     * @throws LibraryRefusedException
     */
    public function restore(string $id): LibraryFile
    {
        return $this->connection->transactional(function () use ($id): LibraryFile {
            $file = $this->files->find($id, LibraryFiles::EXCLUSIVE) ?? throw $this->unknown();

            return $file->isTrashed() ? $this->untrash($file, 'quire-media.file_restored') : $file;
        });
    }

    /**
     * Brings back those of the files that are in the trash and in use again, e.g. because an item that kept
     * one in a revision was restored. Call it after the save committed, never in its transaction: two saves
     * that both hold the row and want to change it would wait for each other.
     *
     * @param list<string> $ids
     */
    public function backInUse(array $ids): void
    {
        foreach ($this->files->findMany($ids) as $file) {
            if (!$file->isTrashed()) {
                continue;
            }

            $this->connection->transactional(function () use ($file): void {
                $file = $this->files->find($file->id, LibraryFiles::EXCLUSIVE);

                if ($file instanceof LibraryFile && $file->isTrashed() && [] !== $this->uses->uses([$file->id])[$file->id]) {
                    $this->untrash($file, 'quire-media.file_back_in_use');
                }
            });
        }
    }

    /**
     * Deletes what has been in the trash for the site's number of days. A file that's in use after all goes
     * back to the library. The storage collector deletes the bytes, after its grace period.
     *
     * @return int How many were deleted
     */
    public function purgeDue(): int
    {
        $before = $this->clock->now()->modify(\sprintf('-%d days', max(1, $this->settings->getInt(MediaSettings::TRASH_DAYS))));
        $purged = 0;

        foreach ($this->files->trashedBefore($before) as $id) {
            $purged += $this->connection->transactional(function () use ($id, $before): int {
                $file = $this->files->find($id, LibraryFiles::EXCLUSIVE);

                // Restored, and maybe deleted again, meanwhile
                if (!$file instanceof LibraryFile || !$file->isTrashed() || $file->trashedAt >= $before) {
                    return 0;
                }

                // Anything that starts to refer to the file, asked or not, needs this row too: it waits until we're done
                $this->connection->fetchOne('SELECT 1 FROM quire.storage_object WHERE id = ? FOR UPDATE', [$id]);

                if ([] !== $this->usesOf($file)) {
                    $this->untrash($file, 'quire-media.file_back_in_use');

                    return 0;
                }

                $this->content->release($id);
                $this->connection->executeStatement('DELETE FROM quire.media_file WHERE object_id = ?', [$id]);
                $this->record('quire-media.file_purged', $file);

                return 1;
            });
        }

        return $purged;
    }

    /**
     * Puts another file of the library in every place that uses this one, or in none. This one stays in the
     * library.
     *
     * @param (\Closure(Content): bool)|null $mayChange Whether the person may change the item; null for the operator
     *
     * @throws LibraryRefusedException
     * @throws \Quire\Content\File\Exception\FileNotReplacedException
     * @throws \Quire\Content\File\Exception\FileInUseElsewhereException
     */
    public function replace(string $id, string $with, ?string $actorId = null, ?\Closure $mayChange = null): ReplacedFile
    {
        $file = $this->files->find($id) ?? throw $this->unknown();
        $object = $this->objects->find($id) ?? throw $this->unknown();

        if ($id === $with) {
            throw new LibraryRefusedException('Choose another file: this is the one to replace.');
        }

        $new = $this->files->find($with) ?? throw $this->unknown();

        return $this->content->replace(
            $object,
            function () use ($id, $with): NewFile {
                $locks = [$id => LibraryFiles::EXCLUSIVE, $with => LibraryFiles::SHARED];
                ksort($locks);
                $locked = [];

                foreach ($locks as $file => $lock) {
                    $locked[$file] = $this->files->find($file, $lock) ?? throw $this->unknown();
                }

                $new = $locked[$with];

                if ($new->isTrashed()) {
                    throw $this->gone($new);
                }

                return new NewFile($this->objects->find($with) ?? throw $this->unknown(), $new->name, $new->width, $new->height);
            },
            'quire-media.replace',
            function (ReplacedFile $replaced) use ($file, $new): void {
                $this->record('quire-media.file_replaced', $file, [
                    'with' => $new->id,
                    'with_name' => $new->name,
                    'places' => array_map(self::place(...), $replaced->places),
                    'in_trash' => array_map(self::place(...), $replaced->inTrash),
                    'back_in_review' => $replaced->backInReview,
                ], CommandLine::of('quire:media:replace', [$file->id, $new->id]));
            },
            $actorId,
            $mayChange,
        );
    }

    public function gone(LibraryFile $file): LibraryRefusedException
    {
        return new LibraryRefusedException('“{file}” isn\'t in the library any more. Choose another file.', ['file' => $file->name]);
    }

    private function add(StoredObject $object, string $name, ?int $width, ?int $height, ?string $actorId): LibraryFile
    {
        return $this->connection->transactional(function () use ($object, $name, $width, $height, $actorId): LibraryFile {
            $added = $this->insert($object->id, new FreeNames($this->connection)->of($name), $width, $height, $actorId);
            $file = $this->files->find($object->id) ?? throw $this->unknown();

            if ($added) {
                $this->record('quire-media.file_added', $file);
            }

            return $file;
        });
    }

    private function insert(string $id, string $name, ?int $width, ?int $height, ?string $actorId): bool
    {
        return 1 === $this->connection->executeStatement(
            'INSERT INTO quire.media_file (object_id, name, width, height, added_by, added_at) VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT (object_id) DO NOTHING',
            [$id, $name, $width, $height, $actorId, $this->clock->now()->format(Instant::SQL)],
        );
    }

    private function untrash(LibraryFile $file, string $action): LibraryFile
    {
        $this->connection->executeStatement('UPDATE quire.media_file SET trashed_at = NULL, trashed_by = NULL WHERE object_id = ?', [$file->id]);
        $this->record($action, $file, [], CommandLine::of('quire:media:restore', [$file->id]));

        return $this->files->find($file->id) ?? throw $this->unknown();
    }

    /**
     * @return list<FileUse> Fields that name it, and texts with its address
     */
    private function usesOf(LibraryFile $file): array
    {
        $object = $this->objects->find($file->id);

        return [...$this->uses->uses([$file->id])[$file->id], ...$object instanceof StoredObject ? $this->uses->mentions($object) : []];
    }

    /**
     * @return array<string, string>
     */
    private static function place(FileUse $use): array
    {
        return array_filter(['content' => $use->contentId, 'property' => $use->property, 'pending_revision' => $use->pendingRevisionId], \is_string(...));
    }

    /**
     * @param array<string, mixed> $details
     */
    private function record(string $action, LibraryFile $file, array $details = [], ?string $command = null, bool $coalesce = false): void
    {
        $this->audit->record($action, self::SUBJECT, $file->id, $file->name, $details, $command, coalesce: $coalesce);
    }

    private function unknown(): LibraryRefusedException
    {
        return new LibraryRefusedException('The file isn\'t in the library.');
    }
}
