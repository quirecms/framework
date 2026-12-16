<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Quire\Content\Command\CreateContent;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\ContentWriter;
use Quire\Content\Revision\PendingRevision;
use Quire\Content\Revision\PendingRevisionRepository;
use Quire\Content\Status;
use Quire\Testing\AdminTestCase;
use Quire\User\User;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The editor's bar for a published item, from one state (EditorState): what it says after every action
 * and after a reload, on wide screens and on phones, and whether there's anything to publish.
 */
final class EditorStateTest extends AdminTestCase
{
    use ClockSensitiveTrait;

    private const string BODY = "# Opening hours\n\nMonday to Friday, 9 to 5.\n\nClosed on Sundays.\n";

    /**
     * The bar says where the item stands from one state, after every action and after a reload: its
     * sentence, the short form phones show, what it means, and whether "Publish changes" has anything
     * to publish. A publish, the first and each later one, is "just now" for two minutes, by the clock.
     */
    public function testTheBarSaysWhereTheItemStandsAfterEveryAction(): void
    {
        $clock = self::mockTime(new \DateTimeImmutable('2026-12-16 10:00:00+00:00'));
        \assert($clock instanceof MockClock);
        $this->signIn('editor');
        $post = $this->published();

        $crawler = $this->client->request('GET', $this->editor($post));
        $this->assertState($crawler, 'Published just now · visitors see this version', 'All changes live', false);
        self::assertStringContainsString('only once you choose “Publish changes”', $crawler->filter('.editor-bar__meaning p')->text());

        $clock->modify('+3 minutes');
        $crawler = $this->client->request('GET', $this->editor($post));
        $this->assertState($crawler, 'Published · your edits are saved as a draft as you write', 'All changes live', false);
        self::assertSame('Nothing new to publish', $crawler->filter('#publish-popover [data-content-editor-target=nothingNew]')->text());
        self::assertCount(0, $crawler->filter('#publish-popover [data-content-editor-target=publishable]:not([hidden])'), 'No publish button to press: nothing new.');

        $this->client->submit($this->button($crawler, 'save'), ['title' => 'Opening times']);
        $crawler = $this->client->followRedirect();
        $this->assertState($crawler, 'Published · your changes aren\'t published yet', 'Changes not published', true);
        self::assertCount(1, $crawler->filter('#publish-popover [data-content-editor-target=nothingNew][hidden]'));

        $clock->modify('+10 minutes');
        $this->client->submit($this->button($crawler, 'publish_changes'));
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--success', 'Your changes are published.');
        $this->assertState($crawler, 'Published just now · visitors see this version', 'All changes live', false, 'A second publish is "just now" too, though the item\'s publish date is the first.');
        self::assertSame('2026-12-16T10:00:00+00:00', $this->live($post)->publishedAt?->format(\DATE_ATOM), 'The public date stays the first publish.');

        $this->client->submit($this->button($crawler, 'save'), ['title' => 'Opening hours, again']);
        $crawler = $this->client->followRedirect();
        $this->client->submit($this->button($crawler, 'publish_changes'));
        $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--success', 'Your changes are published.', 'A second Publish works.');
        self::assertSame('Opening hours, again', $this->live($post)->title);
    }

    /**
     * Changes that equal what visitors see (typed, then taken back) are nothing to publish: pressing
     * Publish says so, and publishes, logs and makes nothing. A change to the body's format alone is
     * something to publish, as publishing applies it.
     */
    public function testNothingNewIsNotPublishedAndAFormatChangeIs(): void
    {
        $clock = self::mockTime(new \DateTimeImmutable('2026-12-16 10:00:00+00:00'));
        \assert($clock instanceof MockClock);
        $editor = $this->signIn('editor');
        $post = $this->published();
        $clock->modify('+3 minutes');
        $crawler = $this->client->request('GET', $this->editor($post));
        $this->client->submit($this->button($crawler, 'save'), ['title' => 'Opening times']);
        $crawler = $this->client->followRedirect();
        $this->client->submit($this->button($crawler, 'save'), ['title' => 'Hours']);
        $crawler = $this->client->followRedirect();
        $this->assertState($crawler, 'Published · your edits are saved as a draft as you write', 'All changes live', false, 'Taken back: nothing new.');
        $version = $this->live($post)->version;
        $logged = $this->auditCount();

        $this->client->request('POST', $this->editor($post), $this->formValues($crawler, ['intent' => 'publish_changes']));
        $this->client->followRedirect();

        self::assertSelectorTextSame('.q-notice--success', 'Nothing new to publish');
        self::assertSame($version, $this->live($post)->version, 'Nothing was published.');
        self::assertSame($logged, $this->auditCount(), 'Nothing was logged.');

        // No changes of the user's at all: none are made for it
        $other = $this->published();
        $logged = $this->auditCount();
        $crawler = $this->client->request('GET', $this->editor($other));
        $this->client->request('POST', $this->editor($other), $this->formValues($crawler, ['intent' => 'publish_changes']));
        $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--success', 'Nothing new to publish');
        self::assertSame([], $this->pendingOf($other));
        self::assertSame($logged, $this->auditCount());

        $pending = $this->service(\Quire\Content\Revision\PendingRevisionWriter::class)->create($other->id, $editor->id);
        $this->service(\Quire\Content\Revision\PendingRevisionWriter::class)->update(new \Quire\Content\Command\UpdatePendingRevision($pending->id, $pending->version)->body(self::BODY, 'html'));
        self::assertFalse(\Quire\Admin\Content\EditorState::nothingNew($this->live($other), $this->pendingOf($other)[0]), 'The format alone is a change.');
        $crawler = $this->client->request('GET', $this->editor($other));
        $this->client->submit($this->button($crawler, 'publish_changes'));
        $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--success', 'Your changes are published.');
        self::assertSame('html', $this->live($other)->bodyFormat);
    }

    private function assertState(Crawler $crawler, string $headline, string $short, bool $somethingToPublish, string $message = ''): void
    {
        self::assertSame($headline, $crawler->filter('.editor-bar__headline')->text(), $message);
        self::assertSame($short, $crawler->filter('.editor-bar__short')->text(), $message);
        self::assertSame($somethingToPublish ? null : 'true', $crawler->filter('.editor-bar__publish')->attr('aria-disabled'), $message);
        self::assertSame('Publish changes', trim($crawler->filter('.editor-bar__publish')->getNode(0)?->firstChild->textContent ?? ''), $message);
    }

    /**
     * The editor form's values as the browser sends them, with these instead.
     *
     * @param array<string, string> $with
     *
     * @return array<string, mixed>
     */
    private function formValues(Crawler $crawler, array $with): array
    {
        /** @var array<string, mixed> $values */
        $values = $crawler->filter('#editor-form')->form()->getPhpValues();

        return array_replace($values, $with);
    }

    private function auditCount(): int
    {
        $count = $this->service(\Doctrine\DBAL\Connection::class)->fetchOne('SELECT count(*) FROM quire.audit_entry');
        \assert(\is_int($count));

        return $count;
    }

    private function published(?User $author = null): Content
    {
        $writer = $this->service(ContentWriter::class);
        $post = $writer->create(new CreateContent('post', 'Hours', body: self::BODY, authorId: $author?->id));

        return $writer->transition($post->id, $post->version, Status::PUBLISH);
    }

    private function editor(Content $item): string
    {
        return '/admin/content/post/'.$item->id;
    }

    private function button(Crawler $crawler, string $intent): \Symfony\Component\DomCrawler\Form
    {
        return $crawler->filter(\sprintf('button[name=intent][value="%s"]', $intent))->form();
    }

    private function live(Content $item): Content
    {
        return $this->service(ContentRepository::class)->get($item->id);
    }

    /**
     * @return list<PendingRevision>
     */
    private function pendingOf(Content $item): array
    {
        return $this->service(PendingRevisionRepository::class)->forContent($item->id);
    }
}
