<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Quire\Admin\Audit\AuditEntries;
use Quire\Audit\AuditLog;
use Quire\Content\Command\CreateContent;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\ContentWriter;
use Quire\Content\Revision\CommentAnchor;
use Quire\Content\Revision\PendingRevisionComments;
use Quire\Content\Status;
use Quire\Testing\AdminTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class AuditTest extends AdminTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // Tests that commit leave entries behind; this one's transaction is rolled back.
        $this->connection()->executeStatement('DELETE FROM quire.audit_entry');
    }

    public function testOnlyThoseWhoMaySeeTheAuditLog(): void
    {
        $this->signIn('editor');

        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(0, $crawler->filter('nav a[href="/admin/audit"]'));
        self::assertNotContains('Recent activity', $crawler->filter('.widgets .q-card h2')->each(static fn (Crawler $h2): string => $h2->text()));

        $this->client->request('GET', '/admin/audit');
        self::assertResponseStatusCodeSame(403);

        // Editors don't run console commands: no command after their actions either.
        $post = $this->post('Mine');
        $crawler = $this->client->request('GET', '/admin/content/post');
        $this->client->request('POST', '/admin/content/post', ['_token' => (string) $crawler->filter('form.content-list input[name=_token]')->attr('value'), 'row' => 'transition:publish|'.$post->id]);
        $crawler = $this->client->followRedirect();
        self::assertSelectorExists('.q-notice--success');
        self::assertCount(0, $crawler->filter('.q-command'));
    }

    public function testTheLogSaysWhoDidWhatWhereAndHow(): void
    {
        $admin = $this->showDeveloperDetails($this->signIn('admin'));
        $one = $this->post('One');
        $two = $this->post('Two');

        // A bulk action: one request, two entries, and the commands of both shown after it.
        $crawler = $this->client->request('GET', '/admin/content/post');
        $this->client->request('POST', '/admin/content/post', ['_token' => (string) $crawler->filter('form.content-list input[name=_token]')->attr('value'), 'action' => 'transition:publish', 'ids' => [$one->id, $two->id]]);
        $crawler = $this->client->followRedirect();
        self::assertEqualsCanonicalizing(["bin/console quire:content:transition {$one->id} publish", "bin/console quire:content:transition {$two->id} publish"], explode("\n", $crawler->filter('.q-command__text')->text(normalizeWhitespace: false)));
        self::assertSelectorTextSame('.q-command__label', 'As a command');

        $crawler = $this->client->request('GET', '/admin/audit');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('title', 'Activity · Admin · Quire');
        self::assertSelectorTextSame('h1', 'Who did what');
        self::assertSelectorTextSame('.q-seg [aria-current]', 'People');
        $cards = $crawler->filter('.activity-card');
        self::assertSame(['Admin · Published “One” and 1 more at once', 'Command line: Created 2 posts · Added the user Admin', 'Admin signed in'], $this->said($crawler), 'What was done together, folded.');
        self::assertEqualsCanonicalizing(['Published “One”', 'Published “Two”'], $cards->first()->filter('.activity-card__all li > a')->each(static fn (Crawler $a): string => $a->text()));
        self::assertContains($cards->first()->filter('.activity-card__all a')->attr('href'), ['/admin/content/post/'.$one->id, '/admin/content/post/'.$two->id], 'What it was about, where it is now.');
        self::assertSame('Today', $crawler->filter('.activity-day__title')->text());

        // Narrowed to what was done together: the bulk action, from the developer details.
        $crawler = $this->client->click($cards->first()->selectLink('Done together')->link());
        self::assertSame(['Admin · Published “One” and 1 more at once'], $this->said($crawler));
        self::assertSelectorTextContains('.q-chips', 'Done together');

        // Narrowed by area, by who, and by words.
        $crawler = $this->client->request('GET', '/admin/audit?area=user.');
        self::assertContains('Admin signed in', $this->said($crawler));
        self::assertSelectorTextSame('#activity-area option[selected]', 'People');
        $crawler = $this->client->request('GET', '/admin/audit?actor='.$admin->id);
        self::assertSame(['Admin · Published “One” and 1 more at once', 'Admin signed in'], $this->said($crawler));
        self::assertSelectorTextSame('#activity-actor option[selected]', 'Me');
        self::assertSelectorTextContains('.q-chips', 'By Admin');
        $crawler = $this->client->request('GET', '/admin/audit?q=published');
        self::assertSame(['Admin · Published “One” and 1 more at once'], $this->said($crawler), 'In the words the admin says it.');
        self::assertSelectorTextSame('.activity__found', '2 entries found');
        $crawler = $this->client->request('GET', '/admin/audit?q=two');
        self::assertSame(['Admin · Published “Two”', 'Command line · Created “Two”'], $this->said($crawler), 'And what it\'s about.');
        $crawler = $this->client->request('GET', '/admin/audit?q=nothing-like-it');
        self::assertSame('/admin/audit', $crawler->selectLink('Clear the filters')->attr('href'));
    }

    public function testWhatAJobDidInOneGoIsOneEntry(): void
    {
        $this->signIn('admin');
        $log = $this->service(AuditLog::class);
        $run = '01981c7a-0000-7000-8000-00000000000a';

        // More than a page of it
        for ($i = 1; $i <= 60; ++$i) {
            foreach ([['content.created', []], ['content.transitioned', ['transition' => 'publish', 'from' => 'draft', 'to' => 'published']]] as [$action, $details]) {
                $log->record($action, 'content', \sprintf('01981c7a-0000-7000-8000-%012d', $i), 'Note '.$i, ['type' => 'post', ...$details]);
            }
        }

        $this->connection()->executeStatement("UPDATE quire.audit_entry SET origin = 'job', via = 'Acme\\Sync', actor_id = NULL, actor_name = NULL, correlation_id = ? WHERE subject_label LIKE 'Note %'", [$run]);

        $crawler = $this->client->request('GET', '/admin/audit');
        self::assertSame(['Admin signed in'], array_values(array_filter($this->said($crawler), static fn (string $said): bool => !str_starts_with($said, 'Command line'))), 'People first: what happened on its own isn\'t among it.');

        foreach (['automatic', 'everything'] as $who) {
            $crawler = $this->client->request('GET', '/admin/audit?who='.$who);
            $runs = $crawler->filter('.activity-card__what')->reduce(static fn (Crawler $what): bool => str_starts_with($what->text(), 'Automatic'));
            self::assertCount(1, $runs, $who);
            self::assertStringContainsString('Published 60 posts', $runs->text());
            self::assertStringContainsString('Created 60 posts', $runs->text());
            self::assertCount(0, $crawler->filter('.q-pagination'), 'One entry on one page.');
        }

        $crawler = $this->client->click($crawler->selectLink('Show each')->link());
        self::assertSelectorTextContains('.q-pagination', 'Page 1 of 3');
        $crawler = $this->client->request('GET', '/admin/audit?who=automatic&q=Note+7');
        self::assertEqualsCanonicalizing(['Published “Note 7”', 'Created “Note 7”'], $crawler->filter('.activity-card__all li')->each(static fn (Crawler $part): string => $part->text()), 'Only what matches of it.');
    }

    public function testADayNobodyChangedAnythingSaysSo(): void
    {
        $this->signIn('admin');
        $this->service(AuditLog::class)->record('content.created', 'content', '01981c7a-0000-7000-8000-000000000001', 'Synced', ['type' => 'post']);
        $this->connection()->executeStatement("UPDATE quire.audit_entry SET origin = 'job', actor_id = NULL, actor_name = NULL WHERE subject_label = 'Synced'");
        $this->connection()->executeStatement("UPDATE quire.audit_entry SET occurred_at = occurred_at - interval '2 days', last_at = last_at - interval '2 days' WHERE origin <> 'job'");

        $crawler = $this->client->request('GET', '/admin/audit');
        self::assertSelectorTextSame('.activity-day__quiet', 'No one changed anything today. 1 automatic action');
        self::assertSame('/admin/audit?who=automatic', $crawler->filter('.activity-day__quiet a')->attr('href'));
        self::assertCount(0, $this->client->request('GET', '/admin/audit?q=admin')->filter('.activity-day__quiet'), 'Not while only some are shown.');
    }

    public function testCommentsOnChangesAreSaidInWords(): void
    {
        $admin = $this->signIn('admin');
        $post = $this->content('post', 'Spring draw')->body('Hosts open on Friday.')->published()->create();
        $pending = $this->changes($post)->by($admin)->body('Hosts open on Saturday.')->create();
        $comments = $this->service(PendingRevisionComments::class);
        $comment = $comments->add($pending->id, 'Which day?', $admin->id, new CommentAnchor('body', 'Saturday', 1));
        $comments->resolve($comment->id, $admin->id);

        $crawler = $this->client->request('GET', '/admin/audit');
        $said = $crawler->filter('.activity-card__what')->each(static fn (Crawler $what): string => $what->text());

        self::assertContains('Admin · Commented on changes to “Spring draw”', $said, 'Not its key, with the detail "on" put into it.');
        self::assertContains('Admin · Resolved a comment on changes to “Spring draw”', $said);
    }

    /**
     * @param array<string, mixed> $details
     */
    #[DataProvider('recorded')]
    public function testWhatCoreRecordsIsSaidInWords(string $said, string $action, array $details): void
    {
        $this->signIn('admin');
        $this->content('post', 'Live')->published()->create();
        $about = str_starts_with($action, 'mail.') ? ['user', '01981c7a-0000-7000-8000-000000000001', 'Kim Ono'] : ['personal_data_request', '01981c7a-0000-7000-8000-000000000001', null];
        $this->service(AuditLog::class)->record($action, ...$about, details: $details);

        foreach (['/admin/audit' => '.activity-card', '/admin' => '.latest__entry'] as $page => $entries) {
            $entry = $this->client->request('GET', $page)->filter($entries)->first()->text();
            self::assertStringContainsString($said, $entry, $page);
            self::assertStringNotContainsString('personal_data', $entry, $page);
            self::assertStringNotContainsString('01981c7a', $entry, $page);
            self::assertStringNotContainsString('verified_by', $entry, 'Details without a name are developer details.');
        }
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function recorded(): iterable
    {
        yield 'a copy asked for' => ['Started a request for a copy of someone’s data', 'personal_data.request_created', ['kind' => 'export', 'verified_by' => 'admin_checked']];
        yield 'erasing asked for' => ['Started a request to erase someone’s data', 'personal_data.request_created', ['kind' => 'erase', 'verified_by' => null]];
        yield 'confirmed' => ['Someone confirmed a request about their data by email', 'personal_data.request_confirmed', ['verified_by' => 'email_link']];
        yield 'a copy ready' => ['The copy of someone’s data is ready', 'personal_data.request_completed', ['kind' => 'export', 'status' => 'done', 'counts' => ['core' => ['items' => 2]]]];
        yield 'erased' => ['Someone’s data was erased', 'personal_data.request_completed', ['kind' => 'erase', 'status' => 'done', 'counts' => []]];
        yield 'erased in part' => ['Someone’s data was erased, except for what waits for an admin', 'personal_data.request_completed', ['kind' => 'erase', 'status' => 'needs_admin', 'counts' => []]];
        yield 'failed' => ['A request about someone’s data failed', 'personal_data.request_failed', ['part' => 'core']];
        yield 'closed' => ['Closed a request about someone’s data', 'personal_data.request_closed', []];
        yield 'a retired field emptied' => ['Deleted what a retired field of “Post” held', 'schema.purge', ['base' => '01981c7a-0000-7000-8000-000000000002', 'kind' => 'type', 'document' => 'post', 'field' => 'venue']];
        yield 'one of a type that is gone' => ['Deleted what a retired field held', 'schema.purge', ['base' => '01981c7a-0000-7000-8000-000000000002', 'kind' => 'type', 'document' => 'event', 'field' => 'venue']];
        yield 'an email tested' => ['Sent a test email to Kim Ono', 'mail.tested', []];
        yield 'an email that failed' => ['Tried to send a test email to Kim Ono, but it failed', 'mail.tested', ['failed' => true]];
    }

    public function testUndoingFromTheActivity(): void
    {
        $this->signIn('admin');
        [$one, $two] = [$this->post('One'), $this->post('Two')];
        $crawler = $this->client->request('GET', '/admin/content/post');
        $this->client->request('POST', '/admin/content/post', ['_token' => (string) $crawler->filter('form.content-list input[name=_token]')->attr('value'), 'action' => 'transition:publish', 'ids' => [$one->id, $two->id]]);

        $crawler = $this->client->request('GET', '/admin/audit');
        self::assertCount(1, $crawler->filter('.activity-card button')->reduce(static fn (Crawler $button): bool => str_starts_with($button->text(), 'Undo')), 'Only what can be undone: not creating, not signing in.');
        $this->client->submit($crawler->filter('.activity-card')->first()->selectButton('Undo (Published “One”)')->form());
        self::assertResponseRedirects('/admin/audit', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--success', '2 undone.');
        self::assertSame([Status::DRAFT, Status::DRAFT], [$this->service(ContentRepository::class)->find($one->id)?->status, $this->service(ContentRepository::class)->find($two->id)?->status]);
        self::assertStringStartsWith('Admin · Unpublished', $crawler->filter('.activity-card__what')->first()->text(), 'Recorded like any action.');
        self::assertCount(0, $crawler->filter('.activity-card')->eq(1)->filter('input[name="entries[]"]'), 'Undone once.');
        self::assertNotNull($crawler->filter('.activity-card')->eq(1)->attr('autofocus'), 'Back at what was undone.');
        self::assertCount(0, $this->client->request('GET', '/admin/audit')->filter('.activity-card[autofocus]'), 'Once.');

        $this->settings()->set('site.title', 'Changed');
        $this->connection()->executeStatement('UPDATE quire.audit_entry SET correlation_id = gen_random_uuid()');
        $this->client->submit($this->client->request('GET', '/admin/audit')->filter('.activity-card')->first()->filter('form')->form());
        $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--success', 'Undone: Changed the setting “Site title”');
    }

    public function testExportingWhatIsShown(): void
    {
        $this->showDeveloperDetails($this->signIn('admin'));
        $this->post('One');
        $crawler = $this->client->request('GET', '/admin/audit?area=content.');
        self::assertSame('/admin/audit/export?area=content.', $crawler->selectLink('Export')->attr('href'), 'One of the developer details.');

        $this->client->request('GET', '/admin/audit/export?area=content.');
        $content = $this->client->getInternalResponse()->getContent();
        self::assertResponseHeaderSame('Content-Type', 'application/x-ndjson; charset=utf-8');
        $lines = array_values(array_filter(explode("\n", $content), static fn (string $line): bool => '' !== $line));
        self::assertCount(1, $lines);
        $line = json_decode($lines[0], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($line);
        self::assertSame('content.created', $line['action'] ?? null);
    }

    public function testDetailsCommandsAndLinksFromElsewhere(): void
    {
        $admin = $this->signIn('admin');
        $this->showDeveloperDetails($admin);
        $this->settings()->set('site.title', 'Audited');
        $this->service(AuditLog::class)->record('acme-shop.order_refunded', 'acme-shop.order', '1042', 'Order 1042', ['amount' => 12.5, 'lines' => ['a', 'b']]);
        // Two commands: a test is one process
        $this->connection()->executeStatement('UPDATE quire.audit_entry SET correlation_id = gen_random_uuid()');

        $crawler = $this->client->request('GET', '/admin/audit');
        $setting = $crawler->filter('.activity-card')->eq(1);
        self::assertSame('Changed the setting “Site title”', $setting->filter('.activity-card__what > a:last-child')->text());
        self::assertSame('/admin/settings#value-site-title', $setting->filter('.activity-card__what > a:last-child')->attr('href'));
        self::assertSame('Before: Quire →, After: Audited', $setting->filter('.activity-card__change')->text());
        self::assertSame('bin/console quire:settings:set site.title Audited', $setting->filter('.q-command__text')->text());
        self::assertCount(1, $setting->filter('input[name="entries[]"]'), 'It can be undone.');

        $extension = $crawler->filter('.activity-card')->first();
        self::assertSame('Command line · Changed something', $extension->filter('.activity-card__what')->text(), 'An action without a text says so in words.');
        self::assertSame('acme-shop.order_refunded · 1042', $extension->filter('.q-technical')->text(), 'Which one it was is a developer detail.');
        self::assertSame(['amount: 12.5', 'lines: a, b'], $extension->filter('.activity-card__details div')->each(static fn (Crawler $d): string => $d->filter('dt')->text().': '.$d->filter('dd')->text()));

        $crawler = $this->client->request('GET', '/admin/users/'.$admin->id);
        $crawler = $this->client->click($crawler->selectLink('What they did')->link());
        self::assertSelectorTextSame('#activity-actor option[selected]', 'Me');
        $kim = $this->createUser('Kim Ono', ['editor']);
        $this->client->request('GET', '/admin/audit?actor='.$kim->id);
        self::assertSelectorTextContains('.q-chips', 'By Kim Ono');
        self::assertSame('/admin/audit?who=automatic', $this->client->getCrawler()->selectLink('Automatic')->attr('href'), 'Nothing automatic is Kim\'s.');
        self::assertStringContainsString($kim->id, (string) $this->client->getCrawler()->selectLink('Everything')->attr('href'));

        $this->content('post', 'Live')->published()->create();
        $crawler = $this->client->request('GET', '/admin');
        self::assertContains('Latest', $crawler->filter('.home__aside h2')->each(static fn (Crawler $h2): string => $h2->text()));
    }

    public function testAnItemWhoseTypeIsGoneHasNoLink(): void
    {
        $this->signIn('admin');
        $item = $this->content('post', 'From an extension')->create();
        $entry = $this->service(AuditLog::class)->record('content.created', 'content', $item->id, 'From an extension');
        self::assertNotNull($entry);
        self::assertSame('/admin/content/post/'.$item->id, $this->service(AuditEntries::class)->subjectUrl($entry));

        // As after disabling the extension that brings the type
        $this->service(Connection::class)->executeStatement("UPDATE quire.content SET type = 'gone' WHERE id = ?", [$item->id]);
        $this->service(AuditEntries::class)->reset();
        self::assertNull($this->service(AuditEntries::class)->subjectUrl($entry));
        $crawler = $this->client->request('GET', '/admin/audit');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('From an extension', $crawler->filter('.activity-card')->first()->text());
        self::assertCount(0, $crawler->filter('a[href="/admin/content/gone/'.$item->id.'"]'));
    }

    /**
     * @return list<string>
     */
    private function said(Crawler $page): array
    {
        return $page->filter('.activity-card__what')->each(static fn (Crawler $what): string => $what->text());
    }

    private function post(string $title): Content
    {
        return $this->service(ContentWriter::class)->create(new CreateContent('post', $title));
    }
}
