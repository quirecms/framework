<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Quire\Content\Command\UpdateContent;
use Quire\Content\Content;
use Quire\Content\ContentWriter;
use Quire\Content\Exception\InvalidContentException;
use Quire\Content\ManagedContent;
use Quire\Content\Revision\PendingRevisionWriter;
use Quire\Content\Status;
use Quire\Permission\AccessExplainer;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Items of a managed type are written by their extension's code only: anyone else, the admin included,
 * is refused, so a sync never overwrites a change made by hand.
 */
final class ManagedContentTest extends ExtensionTestCase
{
    use ClockSensitiveTrait;

    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-fixture-managed'];

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testTheOwnerWritesAndNobodyElseDoes(): void
    {
        $refused = $this->refused(fn (): Content => $this->content('synced_doc', 'Install')->create());
        self::assertSame(['type' => 'Synced docs are kept by "quire-fixture-managed" and can\'t be changed here.'], $refused);

        $doc = $this->synced(fn (): Content => $this->content('synced_doc', 'Install')->fields(['version' => '1.0'])->published()->create());
        $writer = $this->service(ContentWriter::class);

        self::assertNotNull($this->refused(static fn (): Content => $writer->update(new UpdateContent($doc->id, $doc->version)->title('Mine'))));
        self::assertNotNull($this->refused(static fn (): Content => $writer->transition($doc->id, $doc->version, Status::UNPUBLISH)));
        self::assertNotNull($this->refused(static fn (): Content => $writer->trash($doc->id, $doc->version)));
        self::assertNotNull($this->refused(fn (): mixed => $this->service(PendingRevisionWriter::class)->create($doc->id)));
        self::assertSame(['Install', 'published'], [$this->title($doc->id), $this->connection()->fetchOne('SELECT status FROM quire.content WHERE id = ?', [$doc->id])], 'Nothing changed.');

        $trashed = $this->synced(fn (): Content => $this->content('synced_doc', 'Old')->trashed()->create());
        self::assertNotNull($this->refused(static fn (): Content => $writer->purge($trashed->id)));
        self::assertNotNull($this->refused(static fn (): Content => $writer->restore($trashed->id)));

        $this->synced(static fn (): Content => $writer->update(new UpdateContent($doc->id, $doc->version)->title('Install Quire')));
        self::assertSame('Install Quire', $this->title($doc->id), 'The owner changes it.');
    }

    public function testAnotherExtensionCannotWriteInTheOwnersName(): void
    {
        $refused = $this->refused(fn (): Content => $this->service(ManagedContent::class)->write('quire-admin', fn (): Content => $this->content('synced_doc', 'Install')->create()));

        self::assertNotNull($refused);
    }

    public function testTheOwnersWritesEndWithItsClosure(): void
    {
        $managed = $this->service(ManagedContent::class);

        try {
            $managed->write('quire-fixture-managed', static fn (): never => throw new \RuntimeException('Sync failed'));
        } catch (\RuntimeException) {
        }

        self::assertNotNull($this->refused(fn (): Content => $this->content('synced_doc', 'Install')->create()), 'A failed sync leaves no write open.');

        $managed->write('quire-fixture-managed', fn (): Content => $this->content('synced_doc', 'One')->create());
        self::assertNotNull($this->refused(fn (): Content => $this->content('synced_doc', 'Two')->create()), 'Nor does one that worked.');
    }

    public function testScheduledItemsArePublishedOnTime(): void
    {
        $clock = self::mockTime(new \DateTimeImmutable('2026-12-10 10:00:00+00:00'));
        $doc = $this->synced(fn (): Content => $this->content('synced_doc', 'Release notes')->scheduled(new \DateTimeImmutable('2026-12-10 12:00:00+00:00'))->create());

        $clock->sleep(3 * 3600);
        $this->service(ContentWriter::class)->publishDue();

        self::assertSame(Status::PUBLISHED, $this->connection()->fetchOne('SELECT status FROM quire.content WHERE id = ?', [$doc->id]));
    }

    public function testTheAdminShowsItemsWithoutWaysToChangeThem(): void
    {
        $doc = $this->synced(fn (): Content => $this->content('synced_doc', 'Install')->published()->create());
        $this->signIn('admin');

        $list = $this->client->request('GET', '/admin/content/synced_doc');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Install', $list->text());
        self::assertCount(0, $list->filter('a[href$="/admin/content/synced_doc/new"]'), 'No way to add one.');

        $this->client->request('GET', '/admin/content/synced_doc/new');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/admin/content/synced_doc/new', ['title' => 'Mine']);
        self::assertResponseStatusCodeSame(403);

        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.content WHERE type = ?', ['synced_doc']));
        self::assertSame('Install', $this->title($doc->id));
    }

    public function testTheAdminIsToldWhyNobodyMayEditThem(): void
    {
        $admin = $this->signIn('admin');
        $explainer = $this->service(AccessExplainer::class);

        $edit = $explainer->explain($admin, 'content.synced_doc.edit_any');
        self::assertFalse($edit->granted);
        self::assertSame(['A rule of core refuses it (Quire\\Permission\\Internal\\ManagedContentRule), whatever roles say.'], $edit->reasons);
        self::assertTrue($explainer->explain($admin, 'content.synced_doc.view_drafts')->granted);
        self::assertSame(['They\'re an admin, and admins have every ability that isn\'t strict.'], $explainer->explain($admin, 'content.post.edit_any')->reasons, 'Nothing about rules for other types.');
    }

    public function testOtherTypesAreUntouched(): void
    {
        $this->signIn('admin');
        $this->client->request('GET', '/admin/content/post/new');
        self::assertResponseIsSuccessful();
        self::assertSame('Hello', $this->content('post', 'Hello')->create()->title);
    }

    /**
     * @template T
     *
     * @param \Closure(): T $writes
     *
     * @return T
     */
    private function synced(\Closure $writes): mixed
    {
        return $this->service(ManagedContent::class)->write('quire-fixture-managed', $writes);
    }

    /**
     * @return array<string, string>|null The violations, or null when it wasn't refused
     */
    private function refused(\Closure $write): ?array
    {
        try {
            $write();
        } catch (InvalidContentException $e) {
            return $e->violations;
        }

        return null;
    }

    private function title(string $id): mixed
    {
        return $this->connection()->fetchOne('SELECT title FROM quire.content WHERE id = ?', [$id]);
    }
}
