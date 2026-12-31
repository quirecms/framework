<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Quire\Action\Actions;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Revision\PendingRevisionRepository;
use Quire\Content\Status;
use Quire\Permission\Permissions;
use Quire\Testing\AdminTestCase;
use Quire\User\Role;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The editor's "More…": taking an item off the site and duplicating it, each undone from its notice,
 * only by whoever did it and while nothing came after it; offered and allowed by the same abilities.
 */
final class EditorMoreTest extends AdminTestCase
{
    public function testMoreOffersWhatThePersonMayDoWithTheItemAsItIs(): void
    {
        $this->signIn('editor');
        $published = $this->content('post', 'Opening hours')->published()->create();
        $draft = $this->content('post', 'Plans')->create();

        self::assertSame(['Save changes', 'Ask for review', 'Unpublish', 'Duplicate'], $this->more($this->client->request('GET', $this->editor($published))), 'Changes are saved as they\'re written, so saving them is here.');
        self::assertSame(['Duplicate'], $this->more($this->client->request('GET', $this->editor($draft))), 'A draft isn\'t on the site.');

        $this->service(Permissions::class)->revoke(Role::EDITOR, ['content.post.create']);
        self::assertSame(['Save changes', 'Ask for review', 'Unpublish'], $this->more($this->client->request('GET', $this->editor($published))));

        $this->service(Permissions::class)->revoke(Role::EDITOR, ['content.post.publish']);
        $crawler = $this->client->request('GET', $this->editor($published));
        self::assertSame(['Save changes'], $this->more($crawler));
        self::assertCount(1, $crawler->filter('.editor-bar__actions > button[name=intent][value=submit]'), 'Who can\'t publish asks for a review next: that stays in the bar.');

        $crawler = $this->client->request('GET', $this->editor($draft));
        self::assertCount(0, $crawler->filter('.editor-more'), 'Nothing to offer, no More….');
        self::assertCount(1, $crawler->filter('.editor-bar__actions > button[name=intent][value=save]'), 'A draft isn\'t saved as it\'s written: saving stays in the bar.');
    }

    public function testUnpublishKeepsThePersonsChangesAndIsUndone(): void
    {
        $editor = $this->signIn('editor');
        $post = $this->content('post', 'Opening hours')->published()->create();
        $this->changes($post)->by($editor)->title('Opening times')->create();
        $crawler = $this->client->request('GET', $this->editor($post));

        $this->client->submit($this->form($crawler, 'Unpublish'));
        $crawler = $this->client->followRedirect();

        self::assertSame(Status::DRAFT, $this->live($post)->status);
        self::assertCount(1, $this->service(PendingRevisionRepository::class)->forContent($post->id), 'Their changes stay.');
        self::assertSame('Opening hours is taken off the site: only people who edit can see it.', $crawler->filter('.q-undo span')->text());
        $entry = $this->assertAudited('content.transitioned', $post->id);
        self::assertSame($entry->id, $crawler->filter('.q-undo input[name=entry]')->attr('value'));

        $this->client->submit($crawler->filter('.q-undo')->form());
        $this->client->followRedirect();

        self::assertSelectorTextSame('.q-notice--success', 'Undone.');
        self::assertSame(Status::PUBLISHED, $this->live($post)->status, 'Back on the site.');
        self::assertResponseIsSuccessful();
    }

    public function testDuplicateOpensACopyOfWhatTheEditorShowsAndIsUndone(): void
    {
        $editor = $this->signIn('editor');
        $post = $this->content('post', 'Opening hours')->published()->create();
        $this->changes($post)->by($editor)->title('Opening times')->create();
        $crawler = $this->client->request('GET', $this->editor($post));

        $this->client->submit($this->form($crawler, 'Duplicate'));
        $crawler = $this->client->followRedirect();

        $copy = $this->copyOf($post);
        self::assertSame($this->editor($copy), parse_url($this->client->getRequest()->getUri(), \PHP_URL_PATH), 'The copy is open.');
        self::assertSame(['Opening times (copy)', Status::DRAFT, $editor->id], [$copy->title, $copy->status, $copy->authorId]);
        self::assertSame('Duplicated: this is the copy.', $crawler->filter('.q-undo span')->text());

        $this->client->submit($crawler->filter('.q-undo')->form());
        $this->client->followRedirect();

        self::assertSame($this->editor($post), parse_url($this->client->getRequest()->getUri(), \PHP_URL_PATH), 'Back to the item it was made from.');
        self::assertSelectorTextSame('.q-notice--success', 'Undone.');
        self::assertTrue($this->service(ContentRepository::class)->get($copy->id)->isTrashed(), 'In the trash, not deleted.');
    }

    public function testAnUndoAfterTheCopyWasChangedSaysWhy(): void
    {
        $this->signIn('editor');
        $post = $this->content('post', 'Opening hours')->published()->create();
        $this->client->submit($this->form($this->client->request('GET', $this->editor($post)), 'Duplicate'));
        $crawler = $this->client->followRedirect();
        $undo = $crawler->filter('.q-undo')->form();

        $this->client->submit($this->button($crawler, 'save'), ['title' => 'Opening hours in winter']);
        $this->client->followRedirect();
        $this->client->submit($undo);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.q-notice--error', 'It couldn’t be undone');
        self::assertFalse($this->copyOf($post)->isTrashed(), 'What was written in it stays.');
    }

    public function testNoUndoIsOfferedThatWouldBeRefused(): void
    {
        $this->signIn('editor');
        $post = $this->content('post', 'Opening hours')->published()->create();
        $this->service(Permissions::class)->revoke(Role::EDITOR, ['content.post.delete']);

        $this->client->submit($this->form($this->client->request('GET', $this->editor($post)), 'Duplicate'));
        $crawler = $this->client->followRedirect();

        $this->assertAudited('content.duplicated', $this->copyOf($post)->id);
        self::assertSame('You may not delete items of this type.', $this->service(Actions::class)->denied('content.trash', ['content' => $this->copyOf($post)->id]));
        self::assertCount(0, $crawler->filter('.q-undo'), 'Taking the copy back moves it to the trash, which they may not.');
        self::assertSelectorTextSame('.q-notice--success', 'Duplicated: this is the copy.');
    }

    public function testTheActionsDecideNotTheMenu(): void
    {
        $this->signIn('editor');
        $post = $this->content('post', 'Opening hours')->published()->create();
        $token = $this->csrfToken('quire_admin_content_editor');

        $this->client->request('POST', $this->editor($post).'/duplicate', ['_token' => 'wrong']);
        self::assertResponseStatusCodeSame(403, 'Without the form\'s token.');

        $this->service(Permissions::class)->revoke(Role::EDITOR, ['content.post.create', 'content.post.publish']);
        $this->client->request('POST', $this->editor($post).'/duplicate', ['_token' => $token]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $this->editor($post).'/unpublish', ['_token' => $token]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(Status::PUBLISHED, $this->live($post)->status);
        self::assertSame([], $this->audited('content.duplicated'));
    }

    public function testOnlyWhoeverDidItUndoesItHere(): void
    {
        $this->signIn('editor');
        $post = $this->content('post', 'Opening hours')->published()->create();
        $this->client->submit($this->form($this->client->request('GET', $this->editor($post)), 'Unpublish'));
        $entry = $this->assertAudited('content.transitioned', $post->id);

        $this->signIn($this->createUser('Grace', [Role::EDITOR], username: 'grace'));
        $this->client->request('POST', '/admin/content-undo', ['_token' => $this->csrfToken('quire_admin_content_editor'), 'entry' => $entry->id]);
        self::assertResponseStatusCodeSame(403, 'Someone else\'s.');

        $this->signIn('admin');
        $this->setSetting('site.title', 'Tournament');
        $setting = $this->assertAudited('setting.changed');
        $this->client->request('POST', '/admin/content-undo', ['_token' => $this->csrfToken('quire_admin_content_editor'), 'entry' => $setting->id]);
        self::assertResponseStatusCodeSame(403, 'Not from More….');
        self::assertSame(Status::DRAFT, $this->live($post)->status);
    }

    /**
     * @return list<string>
     */
    private function more(Crawler $crawler): array
    {
        return $crawler->filter('#more-popover button[type=submit]')->each(static fn (Crawler $button): string => $button->text());
    }

    private function form(Crawler $crawler, string $label): \Symfony\Component\DomCrawler\Form
    {
        return $crawler->filter('#more-popover button[type=submit]')->reduce(static fn (Crawler $button): bool => $label === $button->text())->form();
    }

    private function button(Crawler $crawler, string $intent): \Symfony\Component\DomCrawler\Form
    {
        return $crawler->filter(\sprintf('button[name=intent][value="%s"]', $intent))->form();
    }

    private function editor(Content $item): string
    {
        return '/admin/content/post/'.$item->id;
    }

    private function live(Content $item): Content
    {
        return $this->service(ContentRepository::class)->get($item->id);
    }

    private function copyOf(Content $item): Content
    {
        $entry = $this->assertAudited('content.duplicated');
        self::assertSame($item->id, $entry->details['from'] ?? null);

        return $this->service(ContentRepository::class)->get((string) $entry->subjectId);
    }
}
