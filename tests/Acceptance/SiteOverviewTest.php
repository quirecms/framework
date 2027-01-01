<?php

declare(strict_types=1);

namespace App\Tests\Acceptance;

use Quire\Admin\Site\SiteStatement;
use Quire\Forms\Internal\Admin\RecipientsStatement;
use Quire\Forms\Internal\Forms;
use Quire\Forms\Internal\Recipients;
use Quire\Mail\Internal\Transports;
use Quire\Newsletter\Internal\Admin\NewsletterController;
use Quire\Permission\Permissions;
use Quire\Seo\SeoSettings;
use Quire\Testing\AdminTestCase;
use Quire\Testing\TestInstallation;
use Quire\User\Mail\MailSetup;
use Quire\User\Mail\UserMailer;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What Quire's extensions say in "Your site right now": what is the case, whatever the settings say.
 */
final class SiteOverviewTest extends AdminTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-forms', 'quire-seo', 'quire-privacy', 'quire-newsletter', 'quire-fixture-pages', 'quire-fixture-forms'];

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testSearchEnginesAsRobotsTxtTellsThem(): void
    {
        $this->signIn('admin');
        self::assertStringContainsString('Fine: Search engines may list the site.', $this->now());

        $this->setSetting(SeoSettings::ROBOTS_RULES, "User-agent: *\nDisallow: /");
        $now = $this->now();
        self::assertStringContainsString('Needs attention: Search engines are told to stay away. robots.txt says “Disallow: /”.', $now);
        self::assertSame('/admin/search-engines#value-quire-seo-robots_rules', $this->client->getCrawler()->filter('.site-now__item:contains("stay away") a')->attr('href'));

        $this->setSetting(SeoSettings::ROBOTS_RULES, "User-agent: GPTBot\nDisallow: /");
        self::assertStringContainsString('Fine: Search engines follow your own rules.', $this->now());
    }

    public function testFormMessagesThatReachNobody(): void
    {
        $this->signIn('admin');
        $this->connection()->executeStatement('UPDATE quire.app_user SET email = NULL');
        $this->withMailServer();
        self::assertStringContainsString('Needs attention: “Get the PDF (no replies)” keeps its messages, but there\'s no address to email them to.', $this->now(), 'The other forms have addresses of their own.');
        self::assertSame('/admin/forms', $this->client->getCrawler()->filter('.site-now__item:contains("Get the PDF") a')->attr('href'));

        // Were it the only form
        $alone = new RecipientsStatement(
            new Forms([['name' => 'contact', 'label' => 'Contact', 'owner' => 'x', 'document' => null, 'fields' => [], 'notify' => [], 'confirmation' => null, 'acknowledge' => false]]),
            $this->service(Recipients::class),
            $this->service(MailSetup::class),
            $this->service(UrlGeneratorInterface::class),
            $this->service(TranslatorInterface::class),
        );
        self::assertSame(['**Form messages aren\'t sent to anyone.**'], array_map(static fn (SiteStatement $statement): string => $statement->text, [...$alone->statements()]));

        $this->setSetting('quire-forms.notify_to', 'office@example.test');
        self::assertStringNotContainsString('messages', $this->now());
    }

    public function testASiteThatCantSendEMailIsSaidOnce(): void
    {
        $this->signIn('admin');
        $this->connection()->executeStatement('UPDATE quire.app_user SET email = NULL');
        $now = $this->now();

        self::assertStringContainsString('The site can\'t send email.', $now);
        self::assertStringNotContainsString('keeps its messages', $now);
    }

    public function testWithoutAnAddressTheAdminsGetThem(): void
    {
        $this->signIn('admin');
        $this->connection()->executeStatement("UPDATE quire.app_user SET email = 'ada@example.test'");
        $this->withMailServer();

        self::assertStringNotContainsString('messages', $this->now());
    }

    public function testNobodyManagesTheNewsletterUntilSomeoneCan(): void
    {
        $this->signIn('admin');
        self::assertStringContainsString('Nobody can manage the newsletter yet. locked', $this->now());
        $this->client->request('GET', (string) $this->client->getCrawler()->filter('.site-now__item--locked a')->attr('href'));
        self::assertStringContainsString('It\'s a protected permission', $this->client->getCrawler()->filter('.refused')->text(), 'It leads to how to get it.');

        $this->service(Permissions::class)->grant('admin', [NewsletterController::ABILITY]);
        $this->signIn('admin');
        self::assertStringNotContainsString('newsletter', $this->now());
    }

    public function testNoCookieBannerWithoutServices(): void
    {
        $this->signIn('admin');

        self::assertStringContainsString('Fine: Visitors see no cookie banner: nothing on the site needs their consent.', $this->now());
    }

    public function testSomeoneSeesOnlyWhatTheirPermissionsCover(): void
    {
        $this->service(Permissions::class)->grant('editor', ['quire.settings.manage']);
        $this->signIn('editor');
        $now = $this->now();

        self::assertStringContainsString('Search engines', $now);
        self::assertStringNotContainsString('newsletter', $now, 'Only who gives permissions can do something about it.');
        self::assertStringNotContainsString('cookie', $now);
    }

    private function withMailServer(): void
    {
        $this->client->disableReboot();
        self::getContainer()->set(MailSetup::class, new MailSetup($this->service(UserMailer::class), new Transports(['smtp://smtp.example.com:587'])));
    }

    private function now(): string
    {
        $section = $this->client->request('GET', '/admin/settings')->filter('section[aria-labelledby=now-heading]');
        self::assertResponseIsSuccessful();

        return implode(' ', $section->filter('.site-now__text, .site-now__text + p')->each(static fn (Crawler $p): string => $p->text()));
    }
}
