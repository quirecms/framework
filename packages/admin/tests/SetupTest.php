<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Psr\Cache\CacheItemPoolInterface;
use Quire\Admin\Controller\SetupController;
use Quire\Admin\Dashboard\Inbox\ReportOnlyInbox;
use Quire\Backup\BackupLog;
use Quire\Backup\BackupRun;
use Quire\Csp\Csp;
use Quire\Csp\Internal\NoThirdPartySources;
use Quire\Mail\Internal\Transports;
use Quire\Testing\AdminTestCase;
use Quire\User\Mail\MailSetup;
use Quire\User\Mail\UserMailer;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The site's setup in the admin, read-only: its address, email, and security policy, with where each is
 * changed; and a test email, only to the signed-in user's own confirmed address.
 */
final class SetupTest extends AdminTestCase
{
    use ClockSensitiveTrait;

    public function testOnlyThoseWhoManageSettingsSeeIt(): void
    {
        $this->signIn('editor');
        $this->client->request('GET', '/admin/setup');

        self::assertResponseStatusCodeSame(403);
    }

    public function testItShowsTheSetupAndWhereItsChanged(): void
    {
        $this->showDeveloperDetails($this->signIn('admin'));
        $crawler = $this->client->request('GET', '/admin/setup');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('The site sends no emails', $crawler->filter('section[aria-labelledby=setup-mail]')->text(), 'Tests send with null://.');
        self::assertStringNotContainsString('null://', (string) $this->client->getResponse()->getContent(), 'Never the DSN.');
        self::assertStringContainsString('enforced', $crawler->filter('section[aria-labelledby=setup-security]')->text());
        self::assertStringContainsString('config/packages/quire.yaml', $crawler->filter('section[aria-labelledby=setup-security]')->text());
        self::assertCount(1, $crawler->filter('nav.q-site__nav a[href="/admin/setup"][aria-current=page]'));
    }

    public function testItSaysHowTheBackupsWent(): void
    {
        // At noon: shortly after midnight, two hours ago is yesterday
        $now = self::mockTime(new \DateTimeImmutable('2026-12-09 12:00:00+00:00'))->now();
        $admin = $this->signIn('admin');
        $section = fn (): string => $this->client->request('GET', '/admin/setup')->filter('section[aria-labelledby=setup-backups]')->text();
        $backups = $this->service(BackupLog::class);
        self::assertStringContainsString('Nothing has been backed up yet', $section());
        self::assertStringContainsString('bin/console quire:backup', $section(), 'How to, for everyone who sees that there is none.');

        $backups->record(new BackupRun($now->modify('-2 hours'), true));
        self::assertStringContainsString('backed up 2 h ago', $section());
        self::assertStringNotContainsString('bin/console', $section(), 'Once one worked, a developer detail.');

        $backups->record(new BackupRun($now->modify('-5 minutes'), false, problem: 'No space left on /srv'));
        self::assertStringContainsString('The last backup failed: 5 min ago. The last one that worked: 2 h ago.', $section());
        self::assertStringNotContainsString('/srv', $section(), 'Why is a developer detail.');
        $this->showDeveloperDetails($admin);
        self::assertStringContainsString('No space left on /srv', $section());
    }

    public function testItSaysThatBackgroundTasksFailedAndWhyAsADeveloperDetail(): void
    {
        $admin = $this->signIn('admin');
        $this->connection()->executeStatement('DELETE FROM quire.job');
        $this->connection()->executeStatement("INSERT INTO quire.job (body, headers, queue_name, created_at, available_at) VALUES ('x', '[]', 'failed', now(), now())");
        $section = fn (): string => $this->client->request('GET', '/admin/setup')->filter('section[aria-labelledby=setup-tasks]')->text();

        self::assertStringContainsString('Some don\'t run, wait too long or failed', $section());
        self::assertStringNotContainsString('messenger:', $section());
        $this->showDeveloperDetails($admin);
        self::assertStringContainsString('1 job(s) failed after their retries', $section());
    }

    public function testItCountsEmailsThatCouldntBeSentButNeverShowsThem(): void
    {
        $this->signIn('admin');
        $envelope = new Envelope(new SendEmailMessage(new Email()->from('site@example.test')->to('ada@example.test')->subject('Reset your password')->text('https://example.test/reset/secret-link')));
        $this->connection()->executeStatement('DELETE FROM quire.job');
        $this->connection()->executeStatement("INSERT INTO quire.job (body, headers, queue_name, created_at, available_at) VALUES (?, '[]', 'failed', now(), now()), (?, '[]', 'failed', now(), now())", [new PhpSerializer()->encode($envelope)['body'], new PhpSerializer()->encode($envelope)['body']]);

        $crawler = $this->client->request('GET', '/admin/setup');

        $section = $crawler->filter('section[aria-labelledby=setup-mail]')->text();
        self::assertStringContainsString('2 emails couldn\'t be sent, even after retrying. They\'re kept for 7 days, then deleted.', $section);
        $page = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('ada@example.test', $page, 'Who it was for isn\'t shown');
        self::assertStringNotContainsString('secret-link', $page, 'nor what it says.');

        $this->connection()->executeStatement('DELETE FROM quire.job');
        $crawler = $this->client->request('GET', '/admin/setup');
        self::assertStringNotContainsString('couldn\'t be sent', $crawler->filter('section[aria-labelledby=setup-mail]')->text());
    }

    public function testATestEmailGoesOnlyToTheUsersOwnConfirmedAddress(): void
    {
        $this->service(CacheItemPoolInterface::class)->clear();
        $admin = $this->signIn('admin');
        $this->withMailServer();
        $this->connection()->executeStatement('UPDATE quire.app_user SET email = ?, email_verified_at = now() WHERE id = ?', ['admin@site.example', $admin->id]);
        $token = $this->token();

        $this->client->request('POST', '/admin/setup/test-mail', ['_token' => $token, 'to' => 'someone@else.example']);

        self::assertResponseRedirects('/admin/setup');
        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertNotNull($message);
        self::assertEmailAddressContains($message, 'To', 'admin@site.example');
        self::assertStringNotContainsString('someone@else.example', $message->toString());
        self::assertNotEmpty($this->audited('mail.tested', $admin->id));
    }

    public function testNotWithoutAMailServer(): void
    {
        $this->signIn('admin');
        $this->client->request('POST', '/admin/setup/test-mail', ['_token' => $this->token()]);

        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.q-notice--error', 'The site sends no emails');
    }

    public function testNotWithoutAConfirmedAddress(): void
    {
        $admin = $this->signIn('admin');
        $this->withMailServer();
        $this->connection()->executeStatement('UPDATE quire.app_user SET email_verified_at = NULL WHERE id = ?', [$admin->id]);

        $this->client->request('POST', '/admin/setup/test-mail', ['_token' => $this->token()]);

        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.q-notice--error', 'confirm your email address first');
    }

    public function testFiveAnHour(): void
    {
        $this->service(CacheItemPoolInterface::class)->clear();
        $admin = $this->signIn('admin');
        $this->connection()->executeStatement('UPDATE quire.app_user SET email = ?, email_verified_at = now() WHERE id = ?', ['admin@site.example', $admin->id]);
        $token = $this->token();
        $this->withMailServer();

        for ($i = 0; $i <= SetupController::TEST_MAILS; ++$i) {
            $this->client->request('POST', '/admin/setup/test-mail', ['_token' => $token]);
        }

        // The test's requests together: the last one, above the limit, sent none
        self::assertEmailCount(SetupController::TEST_MAILS, message: 'The last one, above the limit.');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.q-notice--error', 'test emails in the last hour');
    }

    public function testHomeWarnsWhenTheSecurityPolicyOnlyReportsInProduction(): void
    {
        $urls = $this->service(UrlGeneratorInterface::class);
        $translator = $this->service(TranslatorInterface::class);
        $reporting = new Csp(new NoThirdPartySources(), reportOnly: true);

        self::assertCount(1, [...new ReportOnlyInbox($reporting, $urls, $translator, new NativeClock(), 'prod')->items()]);
        self::assertCount(0, [...new ReportOnlyInbox(new Csp(new NoThirdPartySources()), $urls, $translator, new NativeClock(), 'prod')->items()], 'Enforced: nothing to say.');
        self::assertCount(0, [...new ReportOnlyInbox($reporting, $urls, $translator, new NativeClock(), 'dev')->items()], 'Trying a policy out while developing is fine.');
    }

    private function token(): string
    {
        return $this->csrfToken('quire_admin_setup');
    }

    /**
     * The site as if it had a mail server: tests send through null://, which drops emails (and the page
     * says so), but the mailer still sees what's sent.
     */
    private function withMailServer(): void
    {
        $this->client->disableReboot();
        self::getContainer()->set(MailSetup::class, new MailSetup($this->service(UserMailer::class), new Transports(['smtp://smtp.example.com:587'])));
    }
}
