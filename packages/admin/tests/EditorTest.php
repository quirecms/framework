<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Quire\Content\Command\CreateContent;
use Quire\Content\Command\UpdateContent;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\ContentWriter;
use Quire\Content\Status;
use Quire\Permission\Permissions;
use Quire\Testing\AdminTestCase;
use Quire\User\User;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Twig\Environment;

final class EditorTest extends AdminTestCase
{
    public function testCreatingAnItemWithTheForm(): void
    {
        $editor = $this->signIn('editor');
        $crawler = $this->client->request('GET', '/admin/content/post');
        $crawler = $this->client->click($crawler->filter('a.q-btn')->link());

        self::assertSelectorTextSame('h1', 'New post');
        $this->client->submit($crawler->filter('button[name=intent][value="save"]')->form(['title' => 'From the form', 'body' => 'Some *Markdown*.', 'excerpt' => 'In short.']));

        $item = $this->latest();
        self::assertNotNull($item);
        self::assertResponseRedirects('/admin/content/post/'.$item->id, 303);
        self::assertSame(['From the form', 'from-the-form', 'Some *Markdown*.', 'In short.', Status::DRAFT, $editor->id], [$item->title, $item->slug, $item->body, $item->excerpt, $item->status, $item->authorId]);

        $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--success', 'Created.');
        self::assertSelectorTextSame('h1', 'Editing “From the form”');
        self::assertInputValueSame('slug', 'from-the-form');
    }

    public function testMistakesAreShownNextToTheirFieldsAndInASummary(): void
    {
        $this->signIn('editor');
        $crawler = $this->client->request('GET', '/admin/content/post/new');

        $crawler = $this->client->submit($crawler->filter('button[name=intent][value="save"]')->form(['title' => '', 'body' => 'Kept.', 'slug' => 'Not A Slug!']));

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['#title', '#slug'], $crawler->filter('.q-error-summary a')->each(static fn (Crawler $a): string => (string) $a->attr('href')));
        self::assertSame('true', $crawler->filter('#title')->attr('aria-invalid'));
        self::assertSame('title-error', $crawler->filter('#title')->attr('aria-describedby'));
        self::assertSelectorExists('#title-error');
        self::assertSame('Kept.', $crawler->filter('#body')->text(), 'What was entered stays.');
        self::assertNull($this->latest(), 'Nothing was saved.');
    }

    public function testALongTitleWrapsAndStaysOneLine(): void
    {
        $this->signIn('editor');
        $crawler = $this->client->request('GET', '/admin/content/post/new');
        self::assertSame('textarea', $crawler->filter('#title')->nodeName(), 'It wraps, so a long title shows whole.');
        self::assertSame('Title', $crawler->filter('label[for=title]')->text());

        $this->client->submit($crawler->filter('button[name=intent][value="save"]')->form(['title' => " Which check \r\n runs\nfirst? "]));
        self::assertSame('Which check runs first?', $this->latest()?->title, 'Line breaks, e.g. pasted ones, are spaces.');

        $this->client->followRedirect();
        self::assertSame('Which check runs first?', $this->client->getCrawler()->filter('#title')->text(null, false), 'Nothing added around it.');
    }

    public function testPreviewOpensWhatIsOnScreenInANewTab(): void
    {
        $this->signIn('editor');
        $crawler = $this->client->request('GET', '/admin/content/post/new');
        $button = $crawler->filter('.editor-bar__actions button[formaction]');
        self::assertSame(['/admin/content/post/preview/page', '_blank', 'post', 'Preview (opens in a new tab)'], [$button->attr('formaction'), $button->attr('formtarget'), $button->attr('formmethod'), $button->text()]);
        self::assertSelectorNotExists('section.preview', 'One way to preview: the inline one is gone.');

        $crawler = $this->client->submit($button->form(['title' => "Unsaved\r\n draft", 'body' => '# Part one'."\n\n".'Some **bold** text.']));

        self::assertResponseIsSuccessful();
        self::assertSame('Unsaved draft', $crawler->filter('main h1')->text(), 'The title as it is on screen, unsaved.');
        self::assertSame('Preview of your draft · not published', $crawler->filter('main .preview-page__banner')->text());
        self::assertSame('<h1 id="h-part-one">Part one</h1>'."\n".'<p>Some <strong>bold</strong> text.</p>', trim($crawler->filter('main .preview-page .q-prose')->html()));
        self::assertSelectorNotExists('.q-rail', 'A page of its own, without the admin around it.');
        $response = $this->client->getResponse();
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        self::assertTrue($response->headers->has('Content-Security-Policy') || $response->headers->has('Content-Security-Policy-Report-Only'), 'The admin\'s policy applies.');
        self::assertNull($this->latest(), 'Nothing is saved.');

        // A saved item: what's on screen, not what's saved
        $item = $this->post('Saved title');
        $crawler = $this->client->request('GET', '/admin/content/post/'.$item->id);
        $this->client->submit($crawler->filter('.editor-bar__actions button[formaction]')->form(['title' => 'Typed, not saved']));
        self::assertSame('Typed, not saved', $this->client->getCrawler()->filter('main h1')->text());
        self::assertSame('Saved title', $this->service(ContentRepository::class)->get($item->id)->title);

        $this->client->request('POST', '/admin/content/post/preview/page', ['_token' => 'forged', 'title' => 'T', 'body' => '']);
        self::assertResponseStatusCodeSame(403, 'Only with the form\'s token.');
    }

    public function testTheAddressAndChangingIt(): void
    {
        $this->signIn('editor');
        $crawler = $this->client->request('GET', '/admin/content/post/new');
        $line = $crawler->filter('.editor-sheet__address');
        self::assertMatchesRegularExpression('~^Address: \S+/… · from the title · Change address$~u', $line->text(), 'Before a title, its end is "…", from the title.');
        self::assertNotNull($line->filter('[data-content-editor-target="changeAddress"]')->attr('hidden'), 'Nothing to change before there is a title.');

        $token = (string) $crawler->filter('main input[name=_token]')->attr('value');
        $crawler = $this->client->request('POST', '/admin/content/post/placement', ['_token' => $token, 'title' => 'Spring draw', 'slug' => '']);
        self::assertMatchesRegularExpression('~/spring-draw$~', (string) $crawler->filter('.placement')->attr('data-url'), 'With a title, the address the server makes from it.');

        $item = $this->post('Spring draw');
        $crawler = $this->client->request('GET', '/admin/content/post/'.$item->id);
        $line = $crawler->filter('.editor-sheet__address');
        self::assertMatchesRegularExpression('~^Address: \S+/spring-draw · Change address$~u', $line->text(), 'Saved: its own slug, the separator, and a link named for what it does.');
        self::assertSame('Change address', $line->filter('a[href="#slug"]')->text());
        self::assertNull($line->filter('[data-content-editor-target="changeAddress"]')->attr('hidden'));
    }

    public function testAGroupNamedAsTheHeadingIsForScreenReadersOnly(): void
    {
        $twig = $this->service(Environment::class);
        $render = static fn (string $label, string $heading): string => $twig->createTemplate("{% import '@quire_admin/content/edit.html.twig' as editor %}{{ editor.group('Paper', [], group, true, heading) }}")->render(['group' => ['label' => $label, 'position' => 0, 'field' => 'kind', 'choices' => ['Paper']], 'heading' => $heading]);

        self::assertSame('q-sr', new Crawler($render('Paper details', 'Paper details'))->filter('legend')->attr('class'));
        self::assertSame('q-sr', new Crawler($render('Детали за трудот ', 'ДЕТАЛИ ЗА ТРУДОТ'))->filter('legend')->attr('class'), 'Compared without case, in any script, and trimmed.');
        self::assertNull(new Crawler($render('Paper', 'Paper details'))->filter('legend')->attr('class'), 'Another label shows.');
    }

    public function testAnIntentTheEditorDoesNotSendSavesNothing(): void
    {
        $this->signIn('editor');
        $item = $this->post('Kept');
        $crawler = $this->client->request('GET', '/admin/content/post/'.$item->id);
        $token = (string) $crawler->filter('main input[name=_token]')->attr('value');

        // E.g. the inline preview's, from an editor opened before an update
        $this->client->request('POST', '/admin/content/post/'.$item->id, ['_token' => $token, 'intent' => 'preview', 'title' => 'Changed', 'version' => $item->version]);
        self::assertResponseStatusCodeSame(400);
        self::assertSelectorTextContains('main', 'This page is out of date: reload it. Nothing was saved.');
        self::assertSame('Kept', $this->service(ContentRepository::class)->get($item->id)->title);

        $this->client->request('POST', '/admin/content/post/new', ['_token' => $token, 'intent' => 'preview', 'title' => 'New']);
        self::assertResponseStatusCodeSame(400);
        $this->client->request('POST', '/admin/content/post/new', ['_token' => $token, 'intent' => 'discard', 'title' => 'New']);
        self::assertResponseStatusCodeSame(400, 'A new item has nothing to discard.');
        self::assertSame($item->id, $this->latest()?->id, 'Nothing was created.');
    }

    public function testOnlyWhoMayEditOrCreateSeesAPreview(): void
    {
        $member = $this->signIn('member');
        $theirs = $this->post('Theirs', author: $member);
        $others = $this->post('Others');
        $this->service(Permissions::class)->grant('member', ['quire.admin.access', 'content.post.edit_own']);
        $crawler = $this->client->request('GET', '/admin/content/post/'.$theirs->id);
        $token = (string) $crawler->filter('main input[name=_token]')->attr('value');

        $this->client->request('POST', '/admin/content/post/preview/page', ['_token' => $token, 'id' => $theirs->id, 'title' => 'Mine']);
        self::assertResponseIsSuccessful('Their own item: they may edit it.');

        $this->client->request('POST', '/admin/content/post/preview/page', ['_token' => $token, 'id' => $others->id, 'title' => 'Not mine']);
        self::assertResponseStatusCodeSame(404, 'Others\' items aren\'t in their reach.');

        $this->client->request('POST', '/admin/content/post/preview/page', ['_token' => $token, 'title' => 'New']);
        self::assertResponseStatusCodeSame(403, 'A new one takes "create".');
    }

    public function testSavingAndTakingATransition(): void
    {
        $this->signIn('editor');
        $item = $this->post('Draft');
        $crawler = $this->client->request('GET', '/admin/content/post/'.$item->id);

        self::assertSame(['save', 'transition:publish', 'transition:schedule'], $crawler->filter('.editor-page button[name=intent]')->each(static fn (Crawler $b): string => (string) $b->attr('value')));
        $this->client->submit($crawler->filter('button[name=intent][value="transition:publish"]')->form(['title' => 'Published now']));
        $this->client->followRedirect();

        $item = $this->service(ContentRepository::class)->get($item->id);
        self::assertSame(['Published now', Status::PUBLISHED], [$item->title, $item->status]);
        self::assertSelectorTextSame('.q-notice--success', 'Saved, and the status is now: Published.');
    }

    public function testSchedulingInTheSitesTimeZone(): void
    {
        $this->signIn('editor');
        $this->setSetting('site.timezone', 'Europe/Berlin');
        $item = $this->post('Later');
        $crawler = $this->client->request('GET', '/admin/content/post/'.$item->id);
        self::assertSelectorTextContains('label[for=publish_at]', 'Europe/Berlin');

        $this->client->submit($crawler->filter('button[name=intent][value="transition:schedule"]')->form(['publish_at' => '']));
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--error', 'Choose when to publish it.');
        self::assertSame(Status::DRAFT, $this->service(ContentRepository::class)->get($item->id)->status);

        $this->client->submit($crawler->filter('button[name=intent][value="transition:schedule"]')->form(['publish_at' => '2030-01-02T09:30']));

        $item = $this->service(ContentRepository::class)->get($item->id);
        self::assertSame(Status::SCHEDULED, $item->status);
        self::assertSame('2030-01-02T08:30:00+00:00', $item->publishedAt?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM), 'In Berlin, 9:30 is 8:30 UTC in winter.');
    }

    public function testSomeoneElsesChangesAreNeverOverwrittenUnknowingly(): void
    {
        $this->signIn('editor');
        $item = $this->post('Original');
        $crawler = $this->client->request('GET', '/admin/content/post/'.$item->id);
        $form = $crawler->filter('button[name=intent][value="save"]')->form(['title' => 'Mine']);

        // Someone else saves first.
        $this->service(ContentWriter::class)->update(new UpdateContent($item->id, $item->version)->title('Theirs'));

        $crawler = $this->client->submit($form);
        self::assertResponseStatusCodeSame(409);
        self::assertSelectorTextContains('.q-notice--warning', 'Someone saved this item after you opened it.');
        self::assertSelectorTextSame('#title', 'Mine', 'What was entered stays.');
        self::assertSame('Theirs', $this->service(ContentRepository::class)->get($item->id)->title);

        // Saving again replaces their changes, knowingly.
        $this->client->submit($crawler->filter('button[name=intent][value="save"]')->form());
        self::assertResponseRedirects();
        self::assertSame('Mine', $this->service(ContentRepository::class)->get($item->id)->title);
    }

    /**
     * A field that's no longer part of the type (retired in the admin, or its extension disabled) keeps its
     * value through editor saves: the form changes only the fields it shows.
     */
    public function testSavingKeepsValuesOfFieldsTheFormDoesntShow(): void
    {
        $this->signIn('editor');
        $item = $this->post('With a retired field');
        $this->connection()->executeStatement('UPDATE quire.content SET fields = fields || ? WHERE id = ?', ['{"retired": "kept"}', $item->id]);

        $crawler = $this->client->request('GET', '/admin/content/post/'.$item->id);
        self::assertSelectorNotExists('[name="retired"]');
        $this->client->submit($crawler->filter('button[name=intent][value="save"]')->form(['title' => 'Saved again']));
        self::assertResponseRedirects();

        self::assertSame('kept', $this->connection()->fetchOne("SELECT fields ->> 'retired' FROM quire.content WHERE id = ?", [$item->id]));
        self::assertSame('Saved again', $this->service(ContentRepository::class)->get($item->id)->title);
    }

    public function testWhoMayEditWhat(): void
    {
        $member = $this->signIn('member');
        $theirs = $this->post('Theirs', author: $member);
        $others = $this->post('Others');
        $this->service(Permissions::class)->grant('member', ['quire.admin.access', 'content.post.edit_own']);

        $this->client->request('GET', '/admin/content/post/'.$others->id);
        self::assertResponseStatusCodeSame(404, 'Others\' items aren\'t in their reach.');
        $this->client->request('GET', '/admin/content/post/new');
        self::assertResponseStatusCodeSame(403, 'Creating takes "create".');

        $crawler = $this->client->request('GET', '/admin/content/post/'.$theirs->id);
        self::assertResponseIsSuccessful();
        self::assertSame(['save'], $crawler->filter('.editor-page button[name=intent]')->each(static fn (Crawler $b): string => (string) $b->attr('value')), 'Publishing takes "publish".');
        self::assertCount(0, $crawler->filter('#author_id'), 'Only those who may edit anyone\'s choose the author.');

        $this->client->submit($crawler->filter('button[name=intent][value="save"]')->form(['title' => 'Renamed']));
        self::assertSame(['Renamed', $member->id], [$this->service(ContentRepository::class)->get($theirs->id)->title, $this->service(ContentRepository::class)->get($theirs->id)->authorId], 'They stay the author.');

        // Once published, they write changes, which someone who may publish publishes.
        $published = $this->service(ContentWriter::class)->transition($theirs->id, $this->service(ContentRepository::class)->get($theirs->id)->version, Status::PUBLISH);
        $crawler = $this->client->request('GET', '/admin/content/post/'.$published->id);
        self::assertSame(['save', 'submit'], $crawler->filter('.editor-page button[name=intent]')->each(static fn (Crawler $b): string => (string) $b->attr('value')));
        self::assertSelectorNotExists('fieldset.editor__main[disabled]');
    }

    public function testAnEditorTakesAnItemOffTheSite(): void
    {
        $this->signIn('editor');
        $item = $this->post('Old news');

        $crawler = $this->client->request('GET', '/admin/content/post/'.$item->id);
        self::assertNotNull($crawler->filter('#has_page')->attr('checked'), 'Posts have pages of their own.');
        $form = $crawler->filter('button[name=intent][value="save"]')->form();
        $box = $form['has_page'];
        self::assertInstanceOf(ChoiceFormField::class, $box);
        $box->untick();
        $this->client->submit($form);

        $item = $this->service(ContentRepository::class)->get($item->id);
        self::assertFalse($item->hasPage);
        $published = $this->service(ContentWriter::class)->transition($item->id, $item->version, Status::PUBLISH);

        $crawler = $this->client->request('GET', '/admin/content/post/'.$published->id);
        self::assertNull($crawler->filter('#has_page')->attr('checked'));
        self::assertSelectorTextContains('.editor-page', 'No page of its own');
        self::assertSelectorNotExists('.editor-page a:contains("View on the site")');
        self::assertSelectorTextContains('.placement', 'It has no page of its own, so it isn\'t in search results and can\'t be shared.');
        self::assertSelectorNotExists('.placement__search', 'No search result to preview.');

        // Published, its address and place are saved on their own; ticked again, it follows its type once
        // more: stored as the type's default, not as "yes"
        $this->client->submit($crawler->filter('#place-form')->form(['has_page' => '1']));
        self::assertNull($this->service(ContentRepository::class)->get($item->id)->hasPage);
        self::assertSame(Status::PUBLISHED, $this->service(ContentRepository::class)->get($item->id)->status);
    }

    public function testOnlyThoseWhoMayPublishChooseWhetherAnItemHasAPage(): void
    {
        $member = $this->signIn('member');
        $this->service(Permissions::class)->grant('member', ['quire.admin.access', 'content.post.create', 'content.post.edit_own']);
        $theirs = $this->post('Theirs', author: $member);

        $crawler = $this->client->request('GET', '/admin/content/post/new');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#has_page'), 'Not shown to those who may not publish.');

        // Sent anyway, by hand: ignored, on a new item and on their own
        $form = $crawler->filter('button[name=intent][value="save"]')->form(['title' => 'Forged']);
        $this->client->request('POST', $form->getUri(), [...$form->getPhpValues(), 'intent' => 'save', 'has_page_shown' => '1']);
        self::assertNull($this->latest()?->hasPage);

        $form = $this->client->request('GET', '/admin/content/post/'.$theirs->id)->filter('button[name=intent][value="save"]')->form();
        $this->client->request('POST', $form->getUri(), [...$form->getPhpValues(), 'intent' => 'save', 'title' => 'Renamed', 'has_page_shown' => '1']);
        $theirs = $this->service(ContentRepository::class)->get($theirs->id);
        self::assertSame(['Renamed', null], [$theirs->title, $theirs->hasPage]);
    }

    public function testPagesChooseTheirParentButNotThemselvesOrTheirChildren(): void
    {
        $this->signIn('editor');
        $writer = $this->service(ContentWriter::class);
        $about = $writer->create(new CreateContent('page', 'About'));
        $team = $writer->create(new CreateContent('page', 'Team', parentId: $about->id));
        $writer->create(new CreateContent('page', 'Contact'));

        $crawler = $this->client->request('GET', '/admin/content/page/'.$about->id);
        self::assertSame(['(top level)', 'Contact'], $crawler->filter('#parent_id option')->each(static fn (Crawler $o): string => $o->text()));

        $crawler = $this->client->request('GET', '/admin/content/page/'.$team->id);
        self::assertSame($about->id, $crawler->filter('#parent_id option[selected]')->attr('value'));
    }

    private function post(string $title, ?User $author = null): Content
    {
        return $this->service(ContentWriter::class)->create(new CreateContent('post', $title, authorId: $author?->id));
    }

    private function latest(): ?Content
    {
        return $this->service(ContentRepository::class)->query('post')->withoutVisibilityScope()->orderBy('created_at', 'desc')->first();
    }
}
