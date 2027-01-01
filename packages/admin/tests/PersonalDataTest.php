<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Quire\Permission\Permissions;
use Quire\PersonalData\Internal\PersonalDataRequests;
use Quire\Testing\AdminTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Personal data requests in the admin: a strict ability, so admins have it only when granted; a request
 * checked by the admin runs at once; erasing and downloading need a fresh "Confirm it's you"; an account
 * waits for an admin, who closes the request once they acted.
 */
final class PersonalDataTest extends AdminTestCase
{
    public function testAdminsNeedTheAbilityGranted(): void
    {
        $this->signIn('admin');

        $this->client->request('GET', '/admin/personal-data');
        self::assertResponseStatusCodeSame(403);

        $this->grant();
        $this->client->request('GET', '/admin/personal-data');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Personal data requests');
        self::assertSelectorTextContains('main', 'No requests yet.');
    }

    public function testAnExportCheckedByTheAdminRunsAndCanBeDownloadedAfterConfirming(): void
    {
        $this->signIn('admin');
        $this->grant();
        $this->createUser('Ada Lovelace', email: 'ada@example.org');

        $crawler = $this->client->request('GET', '/admin/personal-data/new');
        $this->client->submit($crawler->selectButton('Start the request')->form(['kind' => 'export', 'email' => 'Ada@example.org', 'verification' => 'admin', 'note' => 'Asked in person on 3 May']));
        self::assertResponseRedirects();
        $this->runJobs();

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.q-facts', 'Done');
        self::assertSelectorTextContains('.q-facts', 'Forgotten: the request ended.');
        self::assertSelectorTextContains('.q-facts', 'Asked in person on 3 May');
        self::assertSelectorTextSame('h1', 'Copy of a person\'s data', 'Whose isn\'t known any more.');
        self::assertSelectorTextContains('.request-next', 'Their data is ready');
        self::assertEqualsCanonicalizing(['Account: 2 entries', 'Emails not sent yet: nothing found'], $crawler->filter('.request .q-list li')->each(static fn (Crawler $part): string => $part->text()), 'Its parts by name, without their IDs.');
        $download = $crawler->selectLink('Download the export')->link()->getUri();

        $this->confirmedAgo(null);
        $this->client->request('GET', $download);
        self::assertResponseRedirects();
        self::assertStringContainsString('/admin/confirm', (string) $this->client->getResponse()->headers->get('Location'));

        $this->confirmedAgo(10);
        $this->client->request('GET', $download);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/zip');
    }

    public function testErasingNeedsAFreshConfirmation(): void
    {
        $this->signIn('admin');
        $this->grant();
        $crawler = $this->client->request('GET', '/admin/personal-data/new');
        $form = $crawler->selectButton('Start the request')->form(['kind' => 'erase', 'email' => 'ada@example.org', 'verification' => 'admin', 'note' => 'By phone, called back on the number we have']);

        $this->confirmedAgo(null);
        $this->client->submit($form);

        self::assertResponseRedirects();
        self::assertStringContainsString('/admin/confirm', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.personal_data_request'));
    }

    public function testMistakesAreShownAndNothingIsStarted(): void
    {
        $this->signIn('admin');
        $this->grant();
        $crawler = $this->client->request('GET', '/admin/personal-data/new');

        $this->client->submit($crawler->selectButton('Start the request')->form(['email' => 'not an address', 'verification' => 'admin', 'note' => '']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#email-error', 'Enter the person\'s email address');
        self::assertSelectorTextContains('#note-error', 'Say how you checked it\'s them');

        // Without a mail server, the person can't be asked to confirm
        $this->client->submit($crawler->selectButton('Start the request')->form(['email' => 'ada@example.org', 'verification' => 'email']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#verification-error', 'The site sends no emails');
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.personal_data_request WHERE email IS NOT NULL'));
    }

    public function testAnAccountWaitsForAnAdminWhoClosesTheRequest(): void
    {
        $this->signIn('admin');
        $this->grant();
        $ada = $this->createUser('Ada Lovelace', email: 'ada@example.org');
        $crawler = $this->client->request('GET', '/admin/personal-data/new');
        $this->client->submit($crawler->selectButton('Start the request')->form(['kind' => 'erase', 'email' => 'ada@example.org', 'verification' => 'admin', 'note' => 'Asked in person']));
        $page = (string) $this->client->getResponse()->headers->get('Location');
        $this->runJobs();

        $crawler = $this->client->request('GET', $page);
        self::assertSelectorTextSame('h1', 'Erase the data of ada@example.org');
        self::assertSelectorTextContains('.request-next', 'Waiting for you');
        self::assertSelectorTextContains('.q-facts', 'Waiting for an admin');
        self::assertSelectorTextContains('table', 'The account is kept until an admin deletes it');
        self::assertSame('/admin/users/'.$ada->id.'/delete', parse_url($crawler->selectLink('Delete the account')->link()->getUri(), \PHP_URL_PATH));

        $this->client->submit($this->client->request('GET', '/admin/preferences')->filter('form.prefs')->form(['language' => 'de']));
        $this->client->request('GET', $page);
        self::assertSelectorTextContains('table', 'Konto');
        self::assertSelectorTextContains('table', 'Das Konto bleibt, bis ein Admin es unter Personen löscht.', 'The name and the reason are saved in English.');

        // The sentence as Quire 0.7 saved it
        self::assertSame(1, $this->connection()->executeStatement("UPDATE quire.personal_data_request SET progress = replace(progress::text, 'deletes it under People', 'deletes it under Users')::jsonb WHERE progress::text LIKE '%deletes it under People%'"));

        foreach (['de' => 'ein Admin es unter Personen löscht', 'mk' => 'не ја избрише во „Луѓе“', 'en' => 'deletes it under People'] as $language => $said) {
            $this->client->submit($this->client->request('GET', '/admin/preferences')->filter('form.prefs')->form(['language' => $language]));
            $this->client->request('GET', $page);
            self::assertSelectorTextContains('table', $said);
        }

        $this->client->submit($crawler->selectButton('Close the request')->form(['note' => 'Account deleted, posts given to Grace']));
        $this->client->followRedirect();

        self::assertSelectorTextContains('.q-notice--success', 'The request is closed');
        self::assertSelectorTextContains('.q-facts', 'Closed');
        self::assertSelectorTextSame('h1', 'Erasure of a person\'s data');
        self::assertSelectorNotExists('.request-next', 'Nothing is left to do.');
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.personal_data_request WHERE email IS NOT NULL'));
    }

    private function grant(): void
    {
        $this->service(Permissions::class)->grant('admin', [PersonalDataRequests::ABILITY]);
    }
}
