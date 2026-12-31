<?php

declare(strict_types=1);

namespace Quire\Newsletter\Tests;

use Quire\Newsletter\Internal\Admin\NewsletterController;
use Quire\Newsletter\NewsletterSettings;
use Quire\Permission\Permissions;
use Quire\User\User;
use Symfony\Component\Mime\Email;

/**
 * The newsletter in the admin: only for those given the right, admins too; exporting and sending ask the
 * person to confirm it's them; an issue is written, previewed, tried on oneself and sent once.
 */
final class AdminTest extends NewsletterTestCase
{
    #[\Override]
    protected function bulkTransport(): string
    {
        return 'smtp://bulk.example.test:587';
    }

    public function testEvenAnAdminNeedsTheRight(): void
    {
        $this->signIn('admin');
        $refused = $this->client->request('GET', '/admin/newsletter')->filter('.refused')->text();
        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('You don\'t have “Newsletter” yet Manage the newsletter: see its subscribers, and write and send issuesIt\'s a protected permission: even admins need it given to them. It lets someone see every subscriber, and email all of them in the site\'s name.', $refused);
        self::assertSame('Newsletter locked', $this->client->request('GET', '/admin/newsletter')->filter('.q-site__nav [aria-current=page]')->text(), 'In the list of the site\'s pages, as on the others.');
        self::assertCount(1, $this->client->request('GET', '/admin/settings')->filter('.q-site__nav a[href="/admin/newsletter"] .q-tag'));
        $this->client->request('GET', '/admin/newsletter/subscribers.csv');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/newsletter/issues/new');
        self::assertResponseStatusCodeSame(403);

        $this->grant();
        $this->client->request('GET', '/admin/newsletter');
        self::assertResponseIsSuccessful();
    }

    public function testSubscribersAreListedByStatus(): void
    {
        $this->subscribed('ada@example.test');
        $this->connection()->insert('quire.newsletter_subscriber', ['email' => 'pending@example.test', 'status' => 'pending', 'source' => 'form:pdf', 'wording' => 'x', 'created_at' => '2026-12-01 10:00:00+00']);
        $this->grant();

        $page = $this->client->request('GET', '/admin/newsletter');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('ada@example.test', $page->filter('table')->last()->text());
        self::assertStringNotContainsString('pending@example.test', $page->filter('main')->text());

        $page = $this->client->request('GET', '/admin/newsletter?status=pending');
        self::assertStringContainsString('pending@example.test', $page->filter('table')->last()->text());
        self::assertStringContainsString('form:pdf', $page->filter('table')->last()->text());
    }

    public function testTheCsvTakesAFreshSignInAndIsAudited(): void
    {
        $this->subscribed('ada@example.test');
        $this->connection()->insert('quire.newsletter_subscriber', ['email' => '=cmd@example.test', 'status' => 'pending', 'source' => 'footer', 'wording' => 'x', 'created_at' => '2026-12-01 10:00:00+00']);
        $this->grant();
        $this->confirmedAgo(null);

        $this->client->request('GET', '/admin/newsletter/subscribers.csv');
        self::assertResponseRedirects();
        self::assertStringContainsString('/admin/confirm', (string) $this->client->getResponse()->headers->get('Location'));

        $this->confirmedAgo(0);
        $this->client->request('GET', '/admin/newsletter/subscribers.csv');
        $csv = $this->client->getInternalResponse()->getContent();
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('email,status,source,wording,created_at,confirmed_at,unsubscribed_at', $csv);
        self::assertStringContainsString('ada@example.test,subscribed,footer', $csv);
        self::assertStringContainsString("'=cmd@example.test", $csv, 'A formula is kept as text.');
        $this->assertAudited(NewsletterController::AUDIT_EXPORTED);
    }

    public function testAnIssueIsWrittenPreviewedTriedAndSentOnce(): void
    {
        $this->subscribed('ada@example.test');
        $this->subscribed('bob@example.test');
        $admin = $this->grant();

        $form = $this->client->request('GET', '/admin/newsletter/issues/new');
        $this->client->submit($form->selectButton('Save the draft')->form(['subject' => 'December', 'body' => "Hello.\n\n**Three** papers."]));
        self::assertResponseRedirects();
        $page = $this->client->followRedirect();
        self::assertSelectorTextContains('[role="status"]', 'The draft was saved.');
        self::assertStringContainsString('<strong>Three</strong>', $page->filter('.q-section .q-card')->html(), 'Previewed as subscribers get it.');
        self::assertSelectorTextContains('.q-section a.q-btn', 'Send it to 2 subscribers');

        // Tried on oneself first: the bulk transport, a link that unsubscribes nobody
        $this->client->submit($page->selectButton('Send a test to me')->form());
        $this->jobs();
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role="status"]', 'The test was sent to');
        $test = array_values(array_filter($this->mails(), static fn (Email $mail): bool => $mail->getTo()[0]->getAddress() === $admin->email));
        self::assertCount(1, $test);
        self::assertStringContainsString('its unsubscribe link works for nobody', (string) $test[0]->getTextBody());
        self::assertStringContainsString('/newsletter/unsubscribe/test', (string) $test[0]->getHeaders()->get('List-Unsubscribe')?->getBodyAsString());

        // Sending asks for a fresh sign-in, says how many, and happens once
        $id = $this->connection()->fetchOne('SELECT id FROM quire.newsletter_issue');
        \assert(\is_string($id));
        $this->confirmedAgo(null);
        $this->client->request('GET', '/admin/newsletter/issues/'.$id.'/send');
        self::assertResponseRedirects();
        $this->confirmedAgo(0);
        $confirm = $this->client->request('GET', '/admin/newsletter/issues/'.$id.'/send');
        self::assertStringContainsString('goes to 2 subscribers', $confirm->filter('main')->text());
        $this->client->submit($confirm->selectButton('Send it now')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role="status"]', 'The issue is being sent to 2 subscribers.');
        $this->assertAudited(NewsletterController::AUDIT_SENT, $id);
        self::assertSelectorNotExists('button:contains("Save the draft")');

        $this->client->request('POST', '/admin/newsletter/issues/'.$id.'/send', ['_token' => $this->csrfToken(NewsletterController::CSRF_TOKEN)]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'This issue was sent already.');
        self::assertEquals(2, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_delivery'));
    }

    public function testAFormWithoutItsTokenChangesNothing(): void
    {
        $this->grant();
        $this->client->request('POST', '/admin/newsletter/issues/new', ['subject' => 'X', 'body' => 'Y']);
        self::assertResponseStatusCodeSame(403);
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_issue'));
    }

    public function testAnIssueCanStartFromAPublishedItemOnly(): void
    {
        $this->grant();
        $published = $this->content('page', 'Our new paper')->published(new \DateTimeImmutable('2020-01-01'))->create();
        $draft = $this->content('page', 'A secret draft')->create();

        $form = $this->client->request('GET', '/admin/newsletter/issues/new?item='.$published->id);
        self::assertSame('Our new paper', $form->filter('#subject')->attr('value'));
        self::assertStringContainsString('[Read “Our new paper”](/', $form->filter('#body')->text());

        $form = $this->client->request('GET', '/admin/newsletter/issues/new?item='.$draft->id);
        self::assertSame('', $form->filter('#subject')->attr('value'), 'Subscribers can\'t read drafts.');
    }

    public function testTheRateIsASetting(): void
    {
        self::assertSame(50, $this->settings()->getInt(NewsletterSettings::PER_MINUTE));
    }

    private function grant(): User
    {
        $this->service(Permissions::class)->grant('admin', [NewsletterController::ABILITY]);

        return $this->signIn('admin');
    }
}
