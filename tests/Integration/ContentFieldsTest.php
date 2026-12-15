<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\DBAL\Connection;
use Quire\Content\Command\CreateContent;
use Quire\Content\Command\UpdateContent;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\ContentWriter;
use Quire\Content\Exception\InvalidContentException;
use Quire\Content\Revision\RevisionRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The fields the fixture extension declares (see tests/Fixtures/extensions/hello/extend.php).
 */
final class ContentFieldsTest extends KernelTestCase
{
    private Connection $connection;

    private ContentWriter $writer;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->writer = self::getContainer()->get(ContentWriter::class);
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testValuesAreStoredInTheirTypes(): void
    {
        $post = $this->writer->create(new CreateContent('post', 'Hello', fields: [
            'mood' => 'happy',
            'rating' => 5,
            'score' => 4,
            'tags' => ['php', 'cms'],
            'due' => new \DateTimeImmutable('2026-12-24 15:00'),
            'event_at' => new \DateTimeImmutable('2026-12-24 18:00', new \DateTimeZone('Europe/Berlin')),
            'extra' => ['nested' => [1, 2]],
        ]));

        $stored = $this->get($post);
        self::assertSame(5, $stored->field('rating'));
        self::assertSame(4.0, $stored->field('score'), 'A whole number in a float field stays a float.');
        self::assertSame(['php', 'cms'], $stored->field('tags'));
        self::assertSame('2026-12-24', $stored->field('due'));
        self::assertSame('2026-12-24T17:00:00+00:00', $stored->field('event_at'), 'Stored in UTC, so it sorts as text.');
        self::assertSame(['nested' => [1, 2]], $stored->field('extra'));
        self::assertFalse($stored->field('featured'), 'The declared default.');
    }

    public function testFieldTypesOfExtensions(): void
    {
        // The fixture's color type: "#F80" is stored as "#ff8800", and must be one of the field's palette.
        $post = $this->writer->create(new CreateContent('post', 'Colorful', fields: ['accent' => '#F80']));
        self::assertSame('#ff8800', $this->get($post)->field('accent'));

        foreach (['orange' => 'Expected a color such as "#ff8800".', '#123456' => 'Expected one of the palette\'s colors.'] as $value => $message) {
            try {
                $this->writer->create(new CreateContent('post', 'Wrong', fields: ['accent' => $value]));
                self::fail(\sprintf('"%s" was accepted.', $value));
            } catch (InvalidContentException $e) {
                self::assertSame(['fields.accent' => $message], $e->violations);
            }
        }

        $this->writer->create(new CreateContent('post', 'Dark', fields: ['accent' => '#222']));
        $query = self::getContainer()->get(ContentRepository::class)->query('post')->withoutVisibilityScope();
        self::assertSame(['Colorful'], array_map(static fn (Content $item): string => $item->title, $query->where('fields.accent', '=', '#FF8800')->get()), 'Queries compare in the stored form.');
        self::assertSame(['Dark', 'Colorful'], array_map(static fn (Content $item): string => $item->title, $query->where('fields.accent', '!=', '')->orderBy('fields.accent')->get()));

        $type = self::getContainer()->get(\Quire\Content\Type\ContentTypeRegistry::class)->get('post')->field('accent');
        self::assertSame(['quire-fixture-hello.color', 'color'], [$type?->type, $type?->widget()]);
    }

    public function testDateTimesNeedAnOffset(): void
    {
        $post = $this->writer->create(new CreateContent('post', 'Hello', fields: ['event_at' => '2026-12-24T18:00:00+01:00']));

        self::assertSame('2026-12-24T17:00:00+00:00', $post->field('event_at'));
        self::assertSame(
            ['fields.event_at' => 'Expected a date and time such as "2026-12-24T18:00:00+01:00".'],
            $this->violations(fn (): Content => $this->writer->create(new CreateContent('post', 'Hello', fields: ['event_at' => '2026-12-24 18:00']))),
        );
    }

    public function testInvalidValues(): void
    {
        $violations = $this->violations(fn (): Content => $this->writer->create(new CreateContent('post', 'Hello', fields: [
            'mood' => 'angry',
            'rating' => 6,
            'score' => -1,
            'featured' => 'yes',
            'subtitle' => str_repeat('x', 101),
            'tags' => ['php', 3],
            'due' => '2026-02-30',
            'nope' => 1,
        ])));

        self::assertSame([
            'fields.mood' => 'Expected one of: "happy", "sad".',
            'fields.rating' => 'At most 5.',
            'fields.score' => 'At least 0.',
            'fields.featured' => 'Expected true or false.',
            'fields.subtitle' => 'At most 100 characters.',
            'fields.tags' => 'Expected a list of texts.',
            'fields.due' => 'Expected a date such as "2026-12-24".',
            'fields.nope' => 'Posts have no field "nope". Their fields are: mood, picture, rating, score, featured, subtitle, color, size, tags, due, event_at, extra, accent, cheer.',
        ], $violations);
    }

    public function testRequiredFields(): void
    {
        self::assertSame(['fields.recipient' => 'A value is required.'], $this->violations(fn (): Content => $this->writer->create(new CreateContent('greeting_card', 'Card'))));

        $card = $this->writer->create(new CreateContent('greeting_card', 'Card', fields: ['recipient' => 'Ada']));

        self::assertSame(['fields.recipient' => 'A value is required, so it can\'t be removed.'], $this->violations(fn (): Content => $this->writer->update(new UpdateContent($card->id, 1)->field('recipient', null))));
    }

    public function testAKindsRequiredFieldIsAskedOnlyOfThatKind(): void
    {
        $thanks = $this->writer->create(new CreateContent('greeting_card', 'Thanks', fields: ['recipient' => 'Ada', 'occasion' => 'Thanks', 'gift' => 'Tea']));
        self::assertSame('Tea', $thanks->field('gift'), 'A thank-you card isn\'t asked a birthday\'s age.');

        self::assertSame(['fields.age' => 'A value is required.'], $this->violations(fn (): Content => $this->writer->create(new CreateContent('greeting_card', 'Birthday', fields: ['recipient' => 'Ada', 'occasion' => 'Birthday']))));
        self::assertSame(42, $this->writer->create(new CreateContent('greeting_card', 'Birthday', fields: ['recipient' => 'Ada', 'occasion' => 'Birthday', 'age' => 42]))->field('age'));
        self::assertSame('Ada', $this->writer->create(new CreateContent('greeting_card', 'No occasion', fields: ['recipient' => 'Ada']))->field('recipient'), 'A card without a kind gets no kind\'s fields.');
    }

    public function testChangingTheKindKeepsEveryKindsValues(): void
    {
        $card = $this->writer->create(new CreateContent('greeting_card', 'Card', fields: ['recipient' => 'Ada', 'occasion' => 'Birthday', 'age' => 42]));

        $card = $this->writer->update(new UpdateContent($card->id, 1)->field('occasion', 'Thanks')->field('gift', 'Tea'));
        self::assertSame([42, 'Tea'], [$card->field('age'), $card->field('gift')], 'A thank-you card keeps the age it had as a birthday card.');

        $card = $this->writer->update(new UpdateContent($card->id, 2)->field('occasion', 'Birthday'));
        self::assertSame(['Birthday', 42, 'Tea'], [$card->field('occasion'), $card->field('age'), $card->field('gift')]);

        $card = $this->writer->update(new UpdateContent($card->id, 3)->field('occasion', 'Thanks')->field('age', null));
        self::assertNull($card->field('age'), 'Not a birthday card any more: its age may go.');
        self::assertSame(['fields.age' => 'A value is required.'], $this->violations(fn (): Content => $this->writer->update(new UpdateContent($card->id, 4)->field('occasion', 'Birthday'))), 'Back to a birthday card, it needs an age again.');
    }

    public function testValuesNoLongerDeclaredAreKept(): void
    {
        $post = $this->writer->create(new CreateContent('post', 'Hello', fields: ['mood' => 'happy']));
        // Left behind by an extension that was disabled.
        $this->connection->executeStatement('UPDATE quire.content SET fields = fields || \'{"legacy": true}\' WHERE id = ?', [$post->id]);

        $updated = $this->writer->update(new UpdateContent($post->id, 1)->title('Changed')->field('mood', 'sad'));

        self::assertTrue($updated->field('legacy'), 'Saving other changes still works and keeps the value.');
        self::assertSame(['fields.legacy' => 'Posts have no field "legacy". Their fields are: mood, picture, rating, score, featured, subtitle, color, size, tags, due, event_at, extra, accent, cheer.'], $this->violations(fn (): Content => $this->writer->update(new UpdateContent($post->id, 2)->field('legacy', false))));
    }

    public function testRestoringARevisionKeepsValuesNoLongerDeclared(): void
    {
        $post = $this->writer->create(new CreateContent('post', 'One', fields: ['mood' => 'happy']));
        $post = $this->writer->update(new UpdateContent($post->id, 1)->title('Two')->field('mood', 'sad'));
        $this->connection->executeStatement('UPDATE quire.content SET fields = fields || \'{"legacy": true}\' WHERE id = ?', [$post->id]);
        $this->connection->executeStatement('UPDATE quire.content_revision SET fields = fields || \'{"old": 1}\' WHERE content_id = ?', [$post->id]);

        $first = self::getContainer()->get(RevisionRepository::class)->forContent($post->id)[1];
        $restored = $this->writer->restoreRevision($post->id, $first->id, 2);

        self::assertSame('happy', $restored->field('mood'));
        self::assertTrue($restored->field('legacy'));
        self::assertNull($restored->field('old'), 'Undeclared values in the revision aren\'t brought back.');
    }

    private function get(Content $content): Content
    {
        return self::getContainer()->get(ContentRepository::class)->get($content->id);
    }

    /**
     * @param \Closure(): mixed $operation
     *
     * @return array<string, string>
     */
    private function violations(\Closure $operation): array
    {
        try {
            $operation();
        } catch (InvalidContentException $e) {
            return $e->violations;
        }

        self::fail('The operation was accepted.');
    }
}
