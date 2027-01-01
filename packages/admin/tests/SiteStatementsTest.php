<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Psr\Log\AbstractLogger;
use Quire\Admin\Site\SiteStatement;
use Quire\Admin\Site\SiteStatements;
use Quire\Admin\Site\SiteStatementsInterface;
use Quire\Admin\Tests\Fixtures\FailingStatement;
use Quire\Admin\Tests\Fixtures\OneStatement;
use Quire\Content\Command\CreateContent;
use Quire\Content\ContentWriter;
use Quire\Content\Status;
use Quire\Extension\InstalledExtensions;
use Quire\Mail\Internal\Transports;
use Quire\Testing\AdminTestCase;
use Quire\User\Mail\MailSetup;
use Quire\User\Mail\UserMailer;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Your site right now": what each part says, for whom, and what the admin itself says about the homepage and email.
 */
final class SiteStatementsTest extends AdminTestCase
{
    public function testWhatNeedsAttentionIsFirst(): void
    {
        self::assertSame(['Reviews wait.', 'Reviews are **open**.'], $this->said([[OneStatement::class, null]]));
    }

    public function testEachIsAskedOnlyForWhoMaySeeIt(): void
    {
        $this->signInTo('editor');
        self::assertSame([], $this->said([[FailingStatement::class, 'quire.settings.manage']]), 'Not asked, so it can\'t fail either.');

        $this->signInTo('admin');
        self::assertCount(2, $this->said([[OneStatement::class, 'quire.settings.manage']]));
    }

    public function testOneForItsOwnPageIsntAskedForTheOverview(): void
    {
        self::assertSame(['Reviews wait.', 'Reviews are **open**.'], $this->said([[FailingStatement::class, null, false], [OneStatement::class, null]]), 'Not asked, so it can\'t fail either.');
    }

    public function testOneThatFailsIsSaidAndLoggedAndTheOthersStay(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = $message.' '.(\is_string($context['message'] ?? null) ? $context['message'] : '');
            }
        };
        $said = $this->said([[FailingStatement::class, null], [OneStatement::class, null]], $logger);

        self::assertSame(['acme-reviews couldn\'t be checked.', 'Reviews wait.', 'Said before it failed.', 'Reviews are **open**.'], $said);
        self::assertStringNotContainsString('hunter2', implode(' ', $said), 'Why is for the log.');
        self::assertCount(1, $logger->lines);
        self::assertStringContainsString('hunter2', $logger->lines[0]);
    }

    public function testTheHomepageIsSaidOnlyWhenVisitorsDontSeeIt(): void
    {
        $this->signIn('admin');
        $this->settings()->set('site.homepage', 'listing');
        self::assertStringNotContainsString('homepage', $this->now());

        $writer = $this->service(ContentWriter::class);
        $page = $writer->create(new CreateContent('page', 'Welcome'));
        $this->settings()->set('site.homepage_page', $page->id);
        $this->settings()->set('site.homepage', 'page');
        self::assertStringContainsString('Visitors don\'t see your homepage: the page it shows isn\'t published.', $this->now());

        $page = $writer->transition($page->id, $page->version, Status::PUBLISH);
        self::assertStringNotContainsString('homepage', $this->now());

        $writer->trash($page->id, $page->version);
        self::assertStringContainsString('Visitors don\'t see your homepage', $this->now());
        self::assertSame('/admin/settings#value-site-homepage', $this->client->getCrawler()->filter('.site-now__action')->first()->attr('href'));

        // Set while its extension was there
        $this->connection()->executeStatement("INSERT INTO quire.setting (name, value, updated_at) VALUES ('site.homepage_route', '\"acme_not_there\"', now())");
        $this->settings()->set('site.homepage', 'route');
        self::assertStringContainsString('the extension\'s page it shows isn\'t there', $this->now());
    }

    public function testEMailThatDoesntArriveIsSaidOnce(): void
    {
        $this->signIn('admin');
        self::assertStringContainsString('Needs attention: The site can\'t send email. Invitations, password resets and form messages don\'t reach anyone by email.', $this->now(), 'Tests send with null://.');
        self::assertStringNotContainsString('Emails go out as', $this->now());
        self::assertSame('/admin/setup#setup-mail', $this->client->getCrawler()->filter('.site-now__action')->last()->attr('href'));
    }

    public function testWhoEMailsComeFromAndTheOnesThatFailed(): void
    {
        $this->signIn('admin');
        $this->client->disableReboot();
        self::getContainer()->set(MailSetup::class, new MailSetup($this->service(UserMailer::class), new Transports(['smtp://smtp.example.com:587'])));
        $this->settings()->set('site.title', 'Tournament News');
        self::assertStringContainsString('Fine: Emails go out as Tournament News <noreply@localhost>.', $this->now(), 'As they\'re sent, not as the empty setting says.');

        $this->settings()->set('quire.mail.from', 'News <news@example.com>');
        $envelope = new PhpSerializer()->encode(new Envelope(new SendEmailMessage(new Email()->from('a@example.test')->to('ada@example.test')->subject('Reset your password')->text('x'))));
        $this->connection()->executeStatement("INSERT INTO quire.job (body, headers, queue_name, created_at, available_at) VALUES (?, '[]', 'failed', now(), now())", [$envelope['body']]);
        $now = $this->now();
        self::assertStringContainsString('Emails go out as News <news@example.com>.', $now);
        self::assertStringContainsString('Needs attention: 1 email couldn\'t be sent, even after retrying.', $now);
        self::assertStringNotContainsString('ada@example.test', $now);
    }

    private function now(): string
    {
        $section = $this->client->request('GET', '/admin/settings')->filter('section[aria-labelledby=now-heading]');
        self::assertResponseIsSuccessful();

        return implode(' ', $section->filter('.site-now__text, .site-now__text + p, .site-now__none')->each(static fn (Crawler $p): string => $p->text()));
    }

    /**
     * @param list<array{0: class-string<SiteStatementsInterface>, 1: ?string, 2?: bool}> $providers
     *
     * @return list<string>
     */
    private function said(array $providers, ?AbstractLogger $logger = null): array
    {
        $statements = new SiteStatements(
            array_map(static fn (array $provider): array => ['class' => $provider[0], 'ability' => $provider[1], 'overview' => $provider[2] ?? true, 'owner' => 'acme-reviews'], $providers),
            new ServiceLocator([OneStatement::class => static fn (): OneStatement => new OneStatement(), FailingStatement::class => static fn (): FailingStatement => new FailingStatement()]),
            $this->service(Security::class),
            $this->service(InstalledExtensions::class),
            $this->service(TranslatorInterface::class),
            $logger,
        );

        return array_map(static fn (SiteStatement $statement): string => $statement->text, $statements->all());
    }

    private function signInTo(string $role): void
    {
        $this->signIn($role);
        $this->client->disableReboot();
        $this->client->request('GET', '/admin');
    }
}
