<?php

declare(strict_types=1);

namespace Quire\Forms\Tests;

use Quire\Forms\Internal\Admin\SubmissionsController;
use Quire\Forms\Internal\FormDefinition;
use Quire\Forms\Internal\Forms;
use Quire\Forms\Internal\Submissions;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;

/**
 * Submissions in the admin: only for those who may see them; each as it was sent; exported as CSV a
 * spreadsheet can't run, and deleted, both after confirming it's them, and both in the audit log.
 */
final class SubmissionsAdminTest extends ExtensionTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-fixture-pages', 'quire-forms', 'quire-fixture-forms'];

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testOnlyThoseWhoMaySeeSubmissionsGetThem(): void
    {
        $id = $this->submit(['name' => 'Ada']);

        $this->signIn('editor');
        foreach (['/admin/forms', '/admin/forms/contact', '/admin/forms/contact/'.$id, '/admin/forms/contact/export.csv', '/admin/forms/contact/'.$id.'/delete'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(403, $path);
        }

        $this->signIn('admin');
        $crawler = $this->client->request('GET', '/admin/forms');
        self::assertResponseIsSuccessful();
        self::assertSame('1', trim($crawler->filter('tbody tr td')->text()));
        self::assertStringContainsString('Contact', $crawler->filter('tbody th')->text());
    }

    public function testASubmissionShowsWithTheLabelsItWasSentWith(): void
    {
        $form = $this->form();
        // Sent while "Your name" was called "Full name"
        $declared = $form->declared;
        \assert(\is_array($declared['fields']) && \is_array($declared['fields'][0]));
        $declared['fields'][0]['label'] = 'Full name';
        /** @var array<string, mixed> $declared */
        $id = $this->service(Submissions::class)->store(Forms::definition([...$declared, 'owner' => 'x']), [$form->fields[0]->id => "Ada\nLovelace", $form->fields[1]->id => 'ada@example.test'], 'ada@example.test');
        $this->signIn('admin');

        $crawler = $this->client->request('GET', '/admin/forms/contact');
        self::assertStringContainsString('ada@example.test', $crawler->filter('tbody')->text());

        $crawler = $this->client->request('GET', '/admin/forms/contact/'.$id);
        self::assertResponseIsSuccessful();
        self::assertSame(['Full name', 'Your email'], $crawler->filter('.forms-message-facts dt')->each(static fn ($dt): string => $dt->text()));
        self::assertStringContainsString('Removed on', $crawler->filter('.forms-message-kept')->text());
        self::assertSame('Ada Lovelace', $crawler->filter('h1')->text(), 'Who it\'s from, on one line.');
        self::assertSame('mailto:ada%40example.test', $crawler->filter('a[href^="mailto:"]')->attr('href'));

        $this->client->request('GET', '/admin/forms/other/'.$id);
        self::assertResponseStatusCodeSame(404, 'Only under its own form.');
    }

    public function testAMessageShowsItsTextApartAndLeadsToTheOthers(): void
    {
        $first = $this->submit(['name' => 'Ada', 'topic' => 'Sales', 'message' => "Hello.\nIs Thursday possible?"]);
        $second = $this->submit(['topic' => 'Support', 'message' => 'Second']);
        $third = $this->submit(['name' => 'Cy', 'topic' => 'Support']);
        // When they came decides, not the order they were written in
        $this->connection()->executeStatement("UPDATE quire.forms_submission SET created_at = CASE id::text WHEN ? THEN now() - interval '3 days' WHEN ? THEN now() - interval '2 days' ELSE now() END", [$first, $second]);
        $this->signIn('admin');

        $page = $this->client->request('GET', '/admin/forms/contact/'.$first);
        self::assertSame("Hello.\nIs Thursday possible?", $page->filter('.forms-message-text')->text(normalizeWhitespace: false));
        self::assertSame(['Your name', 'Topic'], $page->filter('.forms-message-facts dt')->each(static fn ($dt): string => $dt->text()));
        self::assertSame(['Newer'], $page->filter('.q-page-head__actions a')->each(static fn ($a): string => $a->text()), 'It\'s the oldest.');
        self::assertCount(0, $page->filter('a[href^="mailto:"]'), 'No address to reply to.');

        $page = $this->client->click($page->selectLink('Newer')->link());
        self::assertStringEndsWith('/'.$second, $this->client->getRequest()->getPathInfo());
        self::assertStringStartsWith('Submission of', $page->filter('h1')->text(), 'Neither a name nor an address.');
        self::assertSame(['Older', 'Newer'], $page->filter('.q-page-head__actions a')->each(static fn ($a): string => $a->text()));

        $page = $this->client->click($page->selectLink('Newer')->link());
        self::assertSame('Cy', $page->filter('h1')->text());
        self::assertSame(['Older'], $page->filter('.q-page-head__actions a')->each(static fn ($a): string => $a->text()));
        self::assertStringEndsWith('/'.$third, $this->client->getRequest()->getPathInfo());
    }

    public function testTheExportIsAfterConfirmingAndRunsNothingInASpreadsheet(): void
    {
        $this->submit(['name' => '=HYPERLINK("https://evil.test","Click")', 'message' => "+1\nline", 'topic' => 'Sales']);
        $this->signIn('admin');

        $this->confirmedAgo(null);
        $this->client->request('GET', '/admin/forms/contact/export.csv');
        self::assertResponseRedirects();
        self::assertStringContainsString('/admin/confirm', (string) $this->client->getResponse()->headers->get('Location'));

        $this->confirmedAgo(0);
        ob_start();
        $this->client->request('GET', '/admin/forms/contact/export.csv');
        $csv = ob_get_clean().$this->client->getInternalResponse()->getContent();
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('text/csv', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith("\u{FEFF}Received,", $csv);
        self::assertStringContainsString('"\'=HYPERLINK(""https://evil.test"",""Click"")"', $csv);
        self::assertStringContainsString("\"'+1\nline\"", $csv);
        self::assertStringContainsString(',Sales,', $csv);
        self::assertAudited(SubmissionsController::AUDIT_EXPORTED, 'contact');
    }

    public function testARefusalNamesTheRightItTakes(): void
    {
        $this->signIn('editor');
        $page = $this->client->request('GET', '/admin/forms');

        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('Seeing form submissions takes the right to do so.', $page->filter('.refused')->text());
        self::assertStringContainsString('It needs “See, export and delete form submissions”. Someone with the role Admin can give it to you.', $page->filter('.refused')->text());
    }

    public function testDeletingIsAfterConfirmingWithTheFormsToken(): void
    {
        $id = $this->submit(['name' => 'Ada']);
        $this->signIn('admin');

        $this->confirmedAgo(null);
        $this->client->request('GET', '/admin/forms/contact/'.$id.'/delete');
        self::assertStringContainsString('/admin/confirm', (string) $this->client->getResponse()->headers->get('Location'));

        $this->confirmedAgo(0);
        $this->client->request('POST', '/admin/forms/contact/'.$id.'/delete', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->service(Submissions::class)->find($id));

        $crawler = $this->client->request('GET', '/admin/forms/contact/'.$id.'/delete');
        $this->client->submit($crawler->filter('.confirm-page form')->form());
        self::assertResponseRedirects('/admin/forms/contact');
        self::assertNull($this->service(Submissions::class)->find($id));
        $entry = $this->assertAudited(SubmissionsController::AUDIT_DELETED, $id);
        self::assertStringNotContainsString('Ada', (string) json_encode($entry->details), 'The log points to what was deleted; it doesn\'t copy it.');
    }

    public function testAFormNoLongerOnTheSiteStillListsItsSubmissions(): void
    {
        $form = $this->form();
        /** @var array<string, mixed> $declared */
        $declared = [...$form->declared, 'name' => 'old_survey', 'label' => 'Old survey', 'owner' => 'x'];
        $id = $this->service(Submissions::class)->store(Forms::definition($declared), [$form->fields[0]->id => 'Ada'], null);
        $this->signIn('admin');

        $crawler = $this->client->request('GET', '/admin/forms');
        self::assertStringContainsString('no longer on the site', $crawler->filter('tbody')->text());
        $this->client->request('GET', '/admin/forms/old_survey/'.$id);
        self::assertResponseIsSuccessful();
    }

    private function form(): FormDefinition
    {
        $form = $this->service(Forms::class)->get('contact');
        \assert($form instanceof FormDefinition);

        return $form;
    }

    /**
     * @param array<string, string> $byName
     */
    private function submit(array $byName): string
    {
        $form = $this->form();
        $values = [];

        foreach ($form->fields as $field) {
            if (isset($byName[$field->name()])) {
                $values[$field->id] = $byName[$field->name()];
            }
        }

        return $this->service(Submissions::class)->store($form, $values, null);
    }
}
