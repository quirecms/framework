<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\ContentTypesParameter;
use Quire\Content\Command\CreateContent;
use Quire\Content\Command\UpdateContent;
use Quire\Content\ContentRepository;
use Quire\Content\ContentWriter;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Field\FieldExpression;
use Quire\Content\Field\FieldType;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Testing\ExtensionTestCase;

/**
 * A field renamed in the admin, while its values move: read under the new name, or the old one where it
 * hasn't moved yet (the new one wins when both are there); written under the new name only, so a value
 * cleared now doesn't come back from the old name; found by queries under either.
 */
final class RenamedFieldTest extends ExtensionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $types = ContentTypesParameter::with(self::getContainer()->getParameter(ContentTypeRegistry::PARAMETER), 'page', new FieldDefinition('subtitle', FieldType::String, 'admin', maxLength: 200, sortable: true, formerly: ['strapline']));
        $types = ContentTypesParameter::with($types, 'page', new FieldDefinition('linked', FieldType::Relation, 'admin', options: ['types' => ['post']], formerly: ['related']));
        self::getContainer()->set(ContentTypeRegistry::class, new ContentTypeRegistry($types));
    }

    public function testItsValueIsReadUnderTheNewNameOrElseTheOld(): void
    {
        $moved = $this->stored(['subtitle' => 'New']);
        $unmoved = $this->stored(['strapline' => 'Old']);
        $both = $this->stored(['subtitle' => 'New', 'strapline' => 'Old']);

        $content = $this->service(ContentRepository::class);
        self::assertSame(['subtitle' => 'New'], $content->get($moved)->fields);
        self::assertSame(['subtitle' => 'Old'], $content->get($unmoved)->fields);
        self::assertSame(['subtitle' => 'New'], $content->get($both)->fields, 'The new name wins.');
    }

    public function testAValueClearedWhileItMovesStaysCleared(): void
    {
        $id = $this->stored(['strapline' => 'Old']);
        $writer = $this->service(ContentWriter::class);
        $item = $this->service(ContentRepository::class)->get($id);

        $writer->update(new UpdateContent($id, $item->version)->field('subtitle', null));

        self::assertSame('{}', $this->connection()->fetchOne('SELECT fields::text FROM quire.content WHERE id = ?', [$id]), 'Neither name is left.');
    }

    public function testAWriteStoresTheNewNameOnly(): void
    {
        $id = $this->stored(['strapline' => 'Old']);
        $item = $this->service(ContentRepository::class)->get($id);

        $this->service(ContentWriter::class)->update(new UpdateContent($id, $item->version)->field('subtitle', 'Changed'));

        self::assertSame('{"subtitle": "Changed"}', $this->connection()->fetchOne('SELECT fields::text FROM quire.content WHERE id = ?', [$id]));
    }

    public function testAValueGivenUnderTheFormerNameIsntStoredUnderIt(): void
    {
        $id = $this->service(ContentWriter::class)->create(new CreateContent('page', 'Old name', fields: ['subtitle' => 'New', 'strapline' => 'Old']))->id;

        self::assertSame('{"subtitle": "New"}', $this->connection()->fetchOne('SELECT fields::text FROM quire.content WHERE id = ?', [$id]), 'Nothing a later read could take for the field\'s value.');
    }

    public function testALinkRemovedWhileItsFieldIsRenamedStaysRemoved(): void
    {
        $writer = $this->service(ContentWriter::class);
        $target = $writer->create(new CreateContent('post', 'Linked'))->id;
        $id = $this->stored(['related' => [$target]]);
        $this->connection()->executeStatement("INSERT INTO quire.content_relation (source_id, field, target_id, position) VALUES (?, 'related', ?, 0)", [$id, $target]);
        $item = $this->service(ContentRepository::class)->get($id);
        self::assertSame([$target], $item->fields['linked'] ?? null);

        $writer->update(new UpdateContent($id, $item->version)->field('linked', []));

        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.content_relation WHERE source_id = ?', [$id]), 'Nothing left to move back under the new name.');
    }

    public function testQueriesFindItUnderEitherName(): void
    {
        $this->stored(['subtitle' => 'b']);
        $this->stored(['strapline' => 'a']);
        $this->stored(['strapline' => 'c']);
        $field = self::getContainer()->get(ContentTypeRegistry::class)->get('page')->fields['subtitle'];

        $sorted = $this->connection()->fetchFirstColumn(\sprintf("SELECT %s FROM quire.content WHERE type = 'page' AND title = 'Renamed' ORDER BY 1", FieldExpression::value($field)));

        self::assertSame(['a', 'b', 'c'], $sorted);
    }

    /**
     * @param array<string, mixed> $fields As stored, under whichever names
     */
    private function stored(array $fields): string
    {
        $id = $this->service(ContentWriter::class)->create(new CreateContent('page', 'Renamed'))->id;
        $this->connection()->executeStatement('UPDATE quire.content SET fields = CAST(? AS jsonb) WHERE id = ?', [json_encode((object) $fields), $id]);

        return $id;
    }
}
