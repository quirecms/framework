<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Quire\Content\Command\CreateContent;
use Quire\Content\ContentWriter;
use Quire\Content\Revision\PendingRevisionWriter;
use Quire\Schema\Internal\ContentFieldsParticipant;
use Quire\Testing\ExtensionTestCase;

/**
 * Moving and removing a content type's field values in batches, in every place core keeps them.
 */
final class ContentFieldsParticipantTest extends ExtensionTestCase
{
    public function testRenamingMovesValuesInBatchesAndKeepsTheNewNameWhereBothAreThere(): void
    {
        $unmoved = $this->stored(['strapline' => 'Old', 'other' => 1]);
        $both = $this->stored(['subtitle' => 'New', 'strapline' => 'Old']);
        $elsewhere = $this->stored(['strapline' => 'Not a page'], 'post');
        $participant = new ContentFieldsParticipant($this->connection());

        self::assertSame(2, $participant->count('content-type', 'page', ['strapline']));
        self::assertSame(1, $participant->rename('content-type', 'page', ['strapline'], 'subtitle', 1), 'One row per batch.');
        self::assertSame(1, $participant->rename('content-type', 'page', ['strapline'], 'subtitle', 1));
        self::assertSame(0, $participant->rename('content-type', 'page', ['strapline'], 'subtitle', 1), 'Done: running it again changes nothing.');
        self::assertSame(0, $participant->count('content-type', 'page', ['strapline']));

        self::assertSame(['other' => 1, 'subtitle' => 'Old'], $this->fields($unmoved));
        self::assertSame(['subtitle' => 'New'], $this->fields($both), 'The new name wins.');
        self::assertSame(['strapline' => 'Not a page'], $this->fields($elsewhere), 'Only the type\'s items.');
        self::assertSame(0, $participant->count('form', 'page', ['strapline']), 'Only content types.');
    }

    public function testRenamingReachesRevisionsPendingChangesAndTheRecordsOfFilesAndLinks(): void
    {
        $writer = $this->service(ContentWriter::class);
        $item = $writer->create(new CreateContent('post', 'Everywhere'));
        $target = $writer->create(new CreateContent('post', 'Linked'))->id;
        $pending = $this->service(PendingRevisionWriter::class)->create($item->id, $this->createUser('Ada Lovelace')->id);
        $object = $this->connection()->fetchOne("INSERT INTO quire.storage_object (disk, key, size, sha256, mime_type, created_at, stored_at) VALUES ('test', 'k', 1, repeat('0', 64), 'text/plain', now(), now()) RETURNING id");
        $old = '{"strapline": "Old"}';
        $this->connection()->executeStatement('UPDATE quire.content SET fields = CAST(? AS jsonb) WHERE id = ?', [$old, $item->id]);
        $this->connection()->executeStatement('UPDATE quire.content_revision SET fields = CAST(? AS jsonb) WHERE content_id = ?', [$old, $item->id]);
        $this->connection()->executeStatement("UPDATE quire.content_pending_revision SET fields = CAST(? AS jsonb), base = jsonb_set(base, '{fields}', CAST(? AS jsonb)) WHERE id = ?", [$old, $old, $pending->id]);
        // A file recorded under both names (a write after the rename), and a link under the old one
        $this->connection()->executeStatement("INSERT INTO quire.content_object (content_id, field, object_id) VALUES (?, 'strapline', ?), (?, 'subtitle', ?)", [$item->id, $object, $item->id, $object]);
        $this->connection()->executeStatement("INSERT INTO quire.content_relation (source_id, field, target_id, position) VALUES (?, 'strapline', ?, 0)", [$item->id, $target]);
        $participant = new ContentFieldsParticipant($this->connection());

        while ($participant->rename('content-type', 'post', ['strapline'], 'subtitle', 500) > 0) {
        }

        self::assertSame(0, $participant->count('content-type', 'post', ['strapline']));
        $new = ['subtitle' => 'Old'];
        self::assertSame($new, $this->fields($item->id));
        self::assertSame([$new], array_map($this->decoded(...), $this->connection()->fetchFirstColumn('SELECT fields FROM quire.content_revision WHERE content_id = ?', [$item->id])));
        $row = $this->connection()->fetchNumeric("SELECT fields, base -> 'fields' FROM quire.content_pending_revision WHERE id = ?", [$pending->id]);
        self::assertIsArray($row);
        self::assertSame([$new, $new], array_map($this->decoded(...), $row));
        self::assertSame(['subtitle'], $this->connection()->fetchFirstColumn('SELECT field FROM quire.content_object WHERE content_id = ?', [$item->id]), 'The duplicate went.');
        self::assertSame(['subtitle'], $this->connection()->fetchFirstColumn('SELECT field FROM quire.content_relation WHERE source_id = ?', [$item->id]));
    }

    public function testRecordsTheNewNameAlreadyHasGoInTheSameBatchAsTheRestMove(): void
    {
        $writer = $this->service(ContentWriter::class);
        $item = $writer->create(new CreateContent('post', 'Linked'))->id;
        $targets = array_map(static fn (int $n): string => $writer->create(new CreateContent('post', 'Target '.$n))->id, range(1, 4));

        // Three links the new name already has, then one under two old names: renamed alone, either would collide
        foreach (\array_slice($targets, 0, 3) as $position => $target) {
            $this->connection()->executeStatement("INSERT INTO quire.content_relation (source_id, field, target_id, position) VALUES (?, 'strapline', ?, ?), (?, 'subtitle', ?, ?)", [$item, $target, $position, $item, $target, $position]);
        }

        $this->connection()->executeStatement("INSERT INTO quire.content_relation (source_id, field, target_id, position) VALUES (?, 'strapline', ?, 3), (?, 'tagline', ?, 3)", [$item, $targets[3], $item, $targets[3]]);
        $participant = new ContentFieldsParticipant($this->connection());

        $batches = 0;

        while ($participant->rename('content-type', 'post', ['strapline', 'tagline'], 'subtitle', 2) > 0) {
            ++$batches;
        }

        self::assertSame(3, $batches, '5 records, 2 a batch.');
        self::assertSame(array_fill(0, 4, 'subtitle'), $this->connection()->fetchFirstColumn('SELECT field FROM quire.content_relation WHERE source_id = ? ORDER BY position', [$item]));
    }

    public function testRecordsOfOneKeyUnderTwoOldNamesBecomeOne(): void
    {
        $writer = $this->service(ContentWriter::class);
        $item = $writer->create(new CreateContent('post', 'Linked'))->id;
        $target = $writer->create(new CreateContent('post', 'Target'))->id;
        // No record under the new name: only the batch itself has the duplicate
        $this->connection()->executeStatement("INSERT INTO quire.content_relation (source_id, field, target_id, position) VALUES (?, 'strapline', ?, 0), (?, 'tagline', ?, 0)", [$item, $target, $item, $target]);

        self::assertSame(2, new ContentFieldsParticipant($this->connection())->rename('content-type', 'post', ['strapline', 'tagline'], 'subtitle', 2));

        self::assertSame(['subtitle'], $this->connection()->fetchFirstColumn('SELECT field FROM quire.content_relation WHERE source_id = ?', [$item]));
    }

    public function testPurgingRemovesEveryName(): void
    {
        $id = $this->stored(['subtitle' => 'New', 'strapline' => 'Old', 'other' => 1]);
        $participant = new ContentFieldsParticipant($this->connection());

        while ($participant->purge('content-type', 'page', ['subtitle', 'strapline'], 500) > 0) {
        }

        self::assertSame(['other' => 1], $this->fields($id));
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function stored(array $fields, string $type = 'page'): string
    {
        $id = $this->service(ContentWriter::class)->create(new CreateContent($type, 'Stored'))->id;
        $this->connection()->executeStatement('UPDATE quire.content SET fields = CAST(? AS jsonb) WHERE id = ?', [json_encode((object) $fields), $id]);

        return $id;
    }

    /**
     * @return array<mixed>
     */
    private function fields(string $id): array
    {
        return $this->decoded($this->connection()->fetchOne('SELECT fields FROM quire.content WHERE id = ?', [$id]));
    }

    /**
     * @return array<mixed>
     */
    private function decoded(mixed $json): array
    {
        $value = \is_string($json) ? json_decode($json, true) : null;

        return \is_array($value) ? $value : [];
    }
}
