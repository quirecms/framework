<?php

declare(strict_types=1);

namespace Quire\Content;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DeadlockException;
use Quire\Content\Command\UpdateContent;
use Quire\Content\Event\ContentUpdated;
use Quire\Content\Exception\ContentOperationCancelledException;
use Quire\Content\Exception\InvalidContentException;
use Quire\Content\Field\ReplacesStorageObjectsInterface;
use Quire\Content\File\Exception\FileInUseElsewhereException;
use Quire\Content\File\Exception\FileNotReplacedException;
use Quire\Content\File\FileReferences;
use Quire\Content\File\FileUse;
use Quire\Content\File\Internal\UsesChangedException;
use Quire\Content\File\NewFile;
use Quire\Content\File\ReplacedFile;
use Quire\Content\File\ReplaceObstacle;
use Quire\Content\Internal\ContentObjects;
use Quire\Content\Internal\Row;
use Quire\Content\Revision\PendingRevision;
use Quire\Content\Revision\PendingRevisionRepository;
use Quire\Content\Revision\PendingRevisionWriter;
use Quire\Content\Type\ContentTypeDefinition;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Settings\Settings;
use Quire\Storage\StoredObject;

/**
 * Changes the stored files that content uses, for all of it at once: puts another in a file's place,
 * removes one, or lets go of one that only kept revisions refer to. {@see ContentFiles} tells which content
 * uses a file.
 *
 * Whoever locks rows of its own for a file does so after the content's, and before the file's in
 * quire.storage_object: changes, items, yours, the file. {@see replace()} and {@see erase()} give the
 * place for it.
 *
 * @experimental
 */
final readonly class ContentFileWriter
{
    /** More places than this aren't changed in one go */
    public const int MOST_PLACES = 200;

    private const int ATTEMPTS = 3;

    public function __construct(
        private Connection $connection,
        private ContentFiles $files,
        private ContentRepository $content,
        private PendingRevisionRepository $pending,
        private ContentTypeRegistry $types,
        private ContentObjects $objects,
        private ContentWriter $writer,
        private PendingRevisionWriter $pendingWriter,
        private ManagedContent $managed,
        private Settings $settings,
    ) {
    }

    /**
     * Lets go of a file that only kept revisions refer to, so it can be collected. Call it in the
     * transaction that found it unused, holding the file's row in quire.storage_object FOR UPDATE: nothing
     * can start using it in between.
     *
     * @return int How many references were released
     */
    public function release(string $objectId): int
    {
        return (int) $this->connection->executeStatement('DELETE FROM quire.content_object WHERE object_id = ? AND revision_id IS NOT NULL', [$objectId]);
    }

    /**
     * Puts another file in every place that uses one: in all of them, or in none.
     *
     * Items are saved by the writer's rules, with a revision each, and changes to them that aren't
     * published yet get the new file too, also in the version they're merged from, so publishing them later
     * doesn't conflict. Approved changes that had the old file wait for a review again. Items in the trash
     * keep the old file. Events are dispatched once everything is committed.
     *
     * @param \Closure(): NewFile            $new       The new file. Runs in the transaction once the content is
     *                                                  locked, to lock what else belongs to both files
     * @param string                         $action    The action this is, for the audit log: it has one entry of
     *                                                  its own, instead of one for each item
     * @param \Closure(ReplacedFile): void   $done      Runs in the transaction at the end, e.g. to record it
     * @param (\Closure(Content): bool)|null $mayChange Whether the person may change the item, as it is now;
     *                                                  null for the operator (console, PHP)
     *
     * @throws FileNotReplacedException    when it can't be replaced somewhere
     * @throws FileInUseElsewhereException when others kept changing the same items
     */
    public function replace(StoredObject $old, \Closure $new, string $action, \Closure $done, ?string $actorId = null, ?\Closure $mayChange = null): ReplacedFile
    {
        return $this->writer->updateTogether($action, function (\Closure $update, \ArrayObject $events) use ($old, $new, $action, $done, $actorId, $mayChange): ReplacedFile {
            $uses = $this->files->uses([$old->id])[$old->id];
            $live = array_values(array_filter($uses, static fn (FileUse $use): bool => !$use->trashed));

            if (\count($live) > self::MOST_PLACES) {
                throw new FileNotReplacedException([], \sprintf('The file is used in %d places, and at most %d can be changed at once.', \count($live), self::MOST_PLACES));
            }

            $items = $this->itemIds($live);
            $changes = $this->lock($items);
            $file = $new();

            // Someone may have saved the old file somewhere, or started changes, before the locks were ours
            if (array_map(get_object_vars(...), $uses) !== array_map(get_object_vars(...), $this->files->uses([$old->id])[$old->id]) || $changes !== $this->changesTo($items)) {
                throw new UsesChangedException();
            }

            $obstacles = [];

            foreach ($this->files->mentions($old) as $mention) {
                if (!$mention->trashed) {
                    $obstacles[] = new ReplaceObstacle(ReplaceObstacle::ADDRESS, $mention->contentId, $mention->property, 'The text has the old file\'s address in it. Change it there first.');
                }
            }

            $backInReview = [];

            foreach ($items as $id) {
                $item = $this->content->get($id);
                $blocked = $this->blocked($item, $mayChange);

                if ($blocked instanceof ReplaceObstacle) {
                    $obstacles[] = $blocked;

                    continue;
                }

                $type = $this->types->get($item->type);
                $fields = $this->withFile($type, $item->id, $item->fields, $old->id, $file, $obstacles);
                $after = $item;

                if ($fields !== $item->fields) {
                    if ($item->takesPendingChanges() && $this->settings->getBool(ContentWriter::APPROVAL_SETTING)) {
                        $obstacles[] = new ReplaceObstacle(ReplaceObstacle::LOCKED, $item->id, 'state', 'The item is published, and changes to it need to be approved first.');

                        continue;
                    }

                    try {
                        $after = $update(new UpdateContent($item->id, $item->version, revisionMessage: 'Replaced a file', actorId: $actorId)->fields($fields));
                    } catch (InvalidContentException $e) {
                        foreach ($e->violations as $property => $message) {
                            $obstacles[] = new ReplaceObstacle(ReplaceObstacle::INVALID, $item->id, $property, $message);
                        }

                        continue;
                    } catch (ContentOperationCancelledException $e) {
                        $obstacles[] = new ReplaceObstacle(ReplaceObstacle::LOCKED, $item->id, 'state', $e->getMessage());

                        continue;
                    }
                }

                foreach ($this->pending->forContent($item->id) as $pending) {
                    $ignored = [];
                    $base = $this->withFile($type, $item->id, $pending->base->fields, $old->id, $file, $ignored);
                    $proposed = $this->withFile($type, $item->id, $pending->proposed->fields, $old->id, $file, $obstacles);
                    $event = $this->pendingWriter->replaceFiles($pending, $type, $base, $proposed, $pending->baseVersion === $item->version ? $after->version : $pending->baseVersion, $action);

                    if ($event instanceof Event\PendingRevisionSaved) {
                        $events->append($event);

                        if ($pending->state !== $event->pendingRevision->state) {
                            $backInReview[] = $pending->id;
                        }
                    }
                }
            }

            if ([] !== $obstacles) {
                throw new FileNotReplacedException($obstacles);
            }

            // The old file must be gone from everywhere now, e.g. also from a field the type no longer has
            $left = array_values(array_filter($this->files->uses([$old->id])[$old->id], static fn (FileUse $use): bool => !$use->trashed));

            if ([] !== array_diff($this->itemIds($left), $items)) {
                // On an item that isn't locked: saved meanwhile
                throw new UsesChangedException();
            }

            if ([] !== $left) {
                throw new FileNotReplacedException(array_map(static fn (FileUse $use): ReplaceObstacle => new ReplaceObstacle(ReplaceObstacle::LOCKED, $use->contentId, $use->property, 'The file can\'t be replaced in this field from here.'), $left));
            }

            $replaced = new ReplacedFile(
                array_map(static fn (FileUse $use): FileUse => new FileUse($file->object->id, $use->contentId, $use->property, $use->pendingRevisionId), $live),
                array_values(array_filter($uses, static fn (FileUse $use): bool => $use->trashed)),
                $backInReview,
            );
            $done($replaced);

            return $replaced;
        }, $this->retried(...));
    }

    /**
     * Removes a file from everything that names it, kept revisions included, without asking the writers'
     * rules: for a file that must go now, e.g. consent withdrawn. Items lose the value and get a new
     * version, so a form opened before can't save it back. Texts with its address in them stay as they are
     * (see {@see ContentFiles::mentions()}).
     *
     * @param \Closure(): void               $lock Runs in the transaction once the content is locked, to lock your own rows
     * @param \Closure(FileReferences): void $done Runs in the transaction at the end, when nothing in content refers to
     *                                             the file any more, e.g. to delete it
     *
     * @throws FileInUseElsewhereException when others kept changing the same items
     */
    public function erase(string $objectId, \Closure $lock, \Closure $done): FileReferences
    {
        return $this->writer->updateTogether(null, function (\Closure $update, \ArrayObject $events) use ($objectId, $lock, $done): FileReferences {
            $references = $this->files->rows($objectId);
            $items = array_values(array_unique(array_column($references, 'item')));
            sort($items);
            $changes = $this->lock($items);
            $lock();
            // Nobody can start to use it from here on: naming a file takes a lock on its row
            $this->connection->fetchOne('SELECT id FROM quire.storage_object WHERE id = ? FOR UPDATE', [$objectId]);

            if ($references !== $this->files->rows($objectId) || $changes !== $this->changesTo($items)) {
                throw new UsesChangedException();
            }

            $before = [];

            foreach ($references as $reference) {
                if (null !== $reference['content_id']) {
                    $before[$reference['content_id']] ??= $this->content->get($reference['content_id']);
                }
            }

            foreach ($references as $reference) {
                [$table, $id] = match (true) {
                    null !== $reference['content_id'] => ['quire.content', $reference['content_id']],
                    null !== $reference['revision_id'] => ['quire.content_revision', $reference['revision_id']],
                    default => ['quire.content_pending_revision', (string) $reference['pending_revision_id']],
                };
                // Under every name of the field while it's renamed, so the file can't come back from an old one
                $names = '{'.implode(',', $this->names($reference['type'], $reference['field'])).'}';
                $this->connection->executeStatement(\sprintf('UPDATE %s SET fields = fields - CAST(? AS text[])%s WHERE id = ?', $table, 'quire.content' === $table ? ', version = version + 1' : ''), [$names, $id]);
            }

            // What changes are merged from is a copy of the item too
            foreach ($items as $item) {
                foreach ($this->pending->forContent($item) as $pending) {
                    $this->eraseFromBase($pending, $objectId);
                }
            }

            $this->connection->executeStatement('DELETE FROM quire.content_object WHERE object_id = ?', [$objectId]);
            $erased = FileReferences::of($references);
            $done($erased);

            // What lists or caches items (the sitemap, the latest items) hears of the change, as from any save
            foreach ($before as $id => $item) {
                $events->append(new ContentUpdated($item, $this->content->get($id)));
            }

            return $erased;
        }, $this->retried(...));
    }

    /**
     * Locks the items and everyone's changes to them, in the order the writers do: changes first.
     *
     * @param list<string> $items Sorted
     *
     * @return list<string> The changes
     */
    private function lock(array $items): array
    {
        $changes = $this->changesTo($items, ' FOR UPDATE');
        $this->connection->fetchFirstColumn('SELECT id FROM quire.content WHERE id = ANY(CAST(? AS uuid[])) ORDER BY id FOR UPDATE', ['{'.implode(',', $items).'}']);

        return $changes;
    }

    /**
     * @param list<string> $items
     *
     * @return list<string>
     */
    private function changesTo(array $items, string $lock = ''): array
    {
        return array_values(array_filter($this->connection->fetchFirstColumn('SELECT id FROM quire.content_pending_revision WHERE content_id = ANY(CAST(? AS uuid[])) ORDER BY id'.$lock, ['{'.implode(',', $items).'}']), \is_string(...)));
    }

    /**
     * @param list<FileUse> $uses
     *
     * @return list<string> Sorted
     */
    private function itemIds(array $uses): array
    {
        $ids = array_values(array_unique(array_map(static fn (FileUse $use): string => $use->contentId, $uses)));
        sort($ids);

        return $ids;
    }

    /**
     * @param (\Closure(Content): bool)|null $mayChange
     */
    private function blocked(Content $item, ?\Closure $mayChange): ?ReplaceObstacle
    {
        return match (true) {
            $mayChange instanceof \Closure && !$mayChange($item) => new ReplaceObstacle(ReplaceObstacle::ACCESS, $item->id, 'state', 'You may not change this item.'),
            !$this->types->has($item->type) => new ReplaceObstacle(ReplaceObstacle::LOCKED, $item->id, 'type', \sprintf('Its type "%s" isn\'t registered: the extension that declares it is disabled.', $item->type)),
            $this->managed->isManaged($item->type) => new ReplaceObstacle(ReplaceObstacle::LOCKED, $item->id, 'type', \sprintf('%s are kept by "%s" and can\'t be changed here.', $this->types->get($item->type)->pluralLabel, $this->types->get($item->type)->owner)),
            default => null,
        };
    }

    /**
     * The fields with the file in the place of the object, wherever they name it.
     *
     * @param array<string, mixed>  $fields
     * @param list<ReplaceObstacle> $obstacles Added to when a field can't take it
     *
     * @return array<string, mixed>
     */
    private function withFile(ContentTypeDefinition $type, string $contentId, array $fields, string $objectId, NewFile $file, array &$obstacles): array
    {
        foreach ($this->objects->fields($type) as $name => [$field, $implementation]) {
            if (null === ($fields[$name] ?? null) || !\in_array($objectId, $implementation->objectIds($fields[$name], $field), true)) {
                continue;
            }

            $refusal = $implementation instanceof ReplacesStorageObjectsInterface ? $implementation->refusesFile($field, $file) : 'Files in this field can\'t be replaced from here.';

            if (null !== $refusal) {
                $obstacles[] = new ReplaceObstacle(ReplaceObstacle::FIELD, $contentId, 'fields.'.$name, $refusal);
            } elseif ($implementation instanceof ReplacesStorageObjectsInterface) {
                $fields[$name] = $implementation->withFile($fields[$name], $field, $objectId, $file);
            }
        }

        return $fields;
    }

    private function eraseFromBase(PendingRevision $pending, string $objectId): void
    {
        $type = $this->content->get($pending->contentId)->type;

        if (!$this->types->has($type)) {
            return;
        }

        $fields = $pending->base->fields;

        foreach ($this->objects->fields($this->types->get($type)) as $name => [$field, $implementation]) {
            if (null !== ($fields[$name] ?? null) && \in_array($objectId, $implementation->objectIds($fields[$name], $field), true)) {
                $this->connection->executeStatement(
                    'UPDATE quire.content_pending_revision SET base = jsonb_set(base, \'{fields}\', (base -> \'fields\') - CAST(? AS text[])) WHERE id = ?',
                    ['{'.implode(',', $field->names()).'}', $pending->id],
                );
            }
        }
    }

    /**
     * The names a field's values may be stored under in items of the type.
     *
     * @return non-empty-list<string>
     */
    private function names(string $type, string $field): array
    {
        if ($this->types->has($type)) {
            foreach ($this->types->get($type)->fields as $definition) {
                if (\in_array($field, $definition->names(), true)) {
                    return $definition->names();
                }
            }
        }

        return [$field];
    }

    /**
     * Runs the transaction, and again when the places changed meanwhile or the database ended it to let another go on.
     * Both can happen in a row, because of the same other person: after a deadlock, the next attempt may
     * start before they commit, and then finds the places changed.
     *
     * @template T
     *
     * @param \Closure(): T $transaction
     *
     * @return T
     */
    private function retried(\Closure $transaction): mixed
    {
        for ($attempt = 1;; ++$attempt) {
            try {
                return $transaction();
            } catch (UsesChangedException|DeadlockException $e) {
                if (self::ATTEMPTS === $attempt) {
                    throw new FileInUseElsewhereException($e);
                }
            }
        }
    }
}
