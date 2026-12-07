<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Quire\Http\SiteAddress;
use Quire\Mail\Internal\Postman;
use Quire\Mail\Internal\Transports;
use Quire\Mail\Mail;
use Quire\Mail\Mailer;
use Quire\Mail\MailNotConfiguredException;
use Quire\Mail\MailSettings;
use Quire\Settings\Settings;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Quire\User\Mail\UserMailer;
use Quire\User\User;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

/**
 * Extensions' emails (Quire\Mail): rendered when sent, in their language, from the site's sender, with
 * links to the site's address; and the account emails on the same path.
 */
final class MailerTest extends ExtensionTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-fixture-pages'];

    private Settings $settings;

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = self::getContainer()->get(Settings::class);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->settings->restoreDefault(MailSettings::FROM);
        $this->settings->restoreDefault('site.locale');
        parent::tearDown();
    }

    public function testAnExtensionsEmailIsRenderedFromItsTemplatesAndSentFromTheSite(): void
    {
        $mailer = $this->mailer();

        $mailer->send(Mail::to('ada@example.test', 'Ada Lovelace')
            ->template('@fixture_pages/email/hello')
            ->subject('Reset your password', domain: 'quire')
            ->context(['message' => 'A <b>message</b>', 'url' => $mailer->link('quire_login')])
            ->replyTo('grace@example.test', 'Grace'));

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        $host = $this->configuredHost();
        self::assertSame(['"Ada Lovelace" <ada@example.test>'], array_map(static fn (\Symfony\Component\Mime\Address $a): string => $a->toString(), $email->getTo()));
        self::assertSame('noreply@'.preg_replace('/^www\./', '', $host), $email->getFrom()[0]->getAddress(), 'From the site, never from someone an extension names.');
        self::assertSame('grace@example.test', $email->getReplyTo()[0]->getAddress());
        self::assertSame('Reset your password', $email->getSubject());
        self::assertStringContainsString('Hello Ada Lovelace,', (string) $email->getTextBody());
        self::assertStringContainsString('A &lt;b&gt;message&lt;/b&gt;', (string) $email->getHtmlBody(), 'The HTML part escapes values');
        self::assertStringContainsString('A <b>message</b>', (string) $email->getTextBody(), 'and the text part prints them as they are.');
        self::assertStringContainsString(self::getContainer()->get(SiteAddress::class)->configured().'/login', (string) $email->getTextBody(), 'Links name the site\'s address.');
        self::assertStringEndsWith($this->settings->getString('site.title')."\n", (string) $email->getTextBody(), 'The text layout signs it with the site\'s title.');
    }

    public function testItsLanguageIsTheEmailsWhateverTheRequestsOrTheWorkersIs(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $request = Request::create('https://'.$this->configuredHost().'/');
        $request->setLocale('mk');
        self::getContainer()->get(RequestStack::class)->push($request);

        $this->mailer()->send($this->hello()->locale('de'));

        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame($translator->trans('Reset your password', [], 'quire', 'de'), $email->getSubject());
        self::assertNotSame('Reset your password', $email->getSubject(), 'German has its own subject.');
        self::assertStringContainsString($translator->trans('Hello {name},', ['name' => 'Ada'], 'quire', 'de'), (string) $email->getTextBody());

        $this->settings->set('site.locale', 'de');
        $this->mailer()->send($this->hello());
        $email = self::getMailerMessage(1);
        self::assertInstanceOf(Email::class, $email);
        self::assertSame($translator->trans('Reset your password', [], 'quire', 'de'), $email->getSubject(), 'Without a language, the site\'s.');
    }

    public function testOnlyTheFinishedEmailWaitsToGoOutNeverItsTemplatesOrVariables(): void
    {
        $user = new User('u1', 'ada@example.test', 'ada', 'Ada', 'hash', ['ROLE_ADMIN'], User::ACTIVE, ['secret' => 'kept out'], new \DateTimeImmutable(), new \DateTimeImmutable(), null);
        $queued = new class implements MailerInterface {
            /** @var list<RawMessage> */
            public array $sent = [];

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                $this->sent[] = $message;
            }
        };

        $this->postman($queued)->send($this->hello()->context(['message' => 'Hi', 'url' => 'https://example.test/x', 'author' => $user]));

        self::assertCount(1, $queued->sent);
        $email = $queued->sent[0];
        self::assertInstanceOf(TemplatedEmail::class, $email);
        self::assertNull($email->getHtmlTemplate());
        self::assertNull($email->getTextTemplate());
        self::assertSame([], $email->getContext());
        $serialized = serialize($email);
        self::assertStringNotContainsString(User::class, $serialized, 'No objects of the context are stored with it.');
        self::assertStringNotContainsString('kept out', $serialized);
        self::assertStringNotContainsString('fixture_pages', $serialized);
        self::assertStringContainsString('https://example.test/x', $serialized);
    }

    public function testTheSendersAddressIsTheSitesWhateverHostARequestNamed(): void
    {
        self::getContainer()->get(RequestStack::class)->push(Request::create('https://evil.test/'));

        $this->mailer()->send($this->hello());
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertStringEndsWith('@'.preg_replace('/^www\./', '', $this->configuredHost()), $email->getFrom()[0]->getAddress());
        self::assertSame(self::getContainer()->get(SiteAddress::class)->configured().'/login', $this->mailer()->link('quire_login'));

        $this->settings->set(MailSettings::FROM, 'News <news@example.test>');
        $this->mailer()->send($this->hello());
        $email = self::getMailerMessage(1);
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('"News" <news@example.test>', $email->getFrom()[0]->toString());
    }

    public function testWithoutAConfiguredAddressTheSenderIsTheTrustedHostsThenLocalhost(): void
    {
        $container = self::getContainer();
        /** @var \ArrayObject<int, RawMessage> $sent */
        $sent = new \ArrayObject();
        $recorder = new readonly class($sent) implements MailerInterface {
            /** @param \ArrayObject<int, RawMessage> $sent */
            public function __construct(private \ArrayObject $sent)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                $this->sent->append($message);
            }
        };
        $address = new SiteAddress($container->get(RouterInterface::class), $container->get(RequestStack::class));
        $postman = new Postman($this->settings, $address, $container->get(TranslatorInterface::class), $container->get(Environment::class), $container->get('twig.mime_body_renderer'), $recorder);
        $container->get(RequestStack::class)->push(Request::create('https://www.mail.example.test/'));

        try {
            Request::setTrustedHosts(['^(www\\.)?mail\\.example\\.test$']);
            $postman->send($this->hello());
            Request::setTrustedHosts([]);
            $postman->send($this->hello());
        } finally {
            Request::setTrustedHosts([]);
        }

        $from = array_map(static fn (RawMessage $email): string => $email instanceof Email ? $email->getFrom()[0]->getAddress() : '', $sent->getArrayCopy());
        self::assertSame(['noreply@mail.example.test', 'noreply@localhost'], $from, 'A host the site trusts, else localhost: never a host it doesn\'t.');
    }

    public function testAVisitorsInputCantAddHeaders(): void
    {
        $this->mailer()->send(Mail::to('ada@example.test', "Ada\r\nBcc: spam@evil.test")
            ->template('@fixture_pages/email/hello')
            ->subject('Hi {name}', ['name' => "x\r\nBcc: spam@evil.test"], 'quire')
            ->context(['message' => 'Hi', 'url' => 'https://example.test/'])
            ->replyTo('grace@example.test', "Grace\nCc: spam@evil.test"));

        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        $headers = $email->getHeaders()->toString();
        self::assertDoesNotMatchRegularExpression('/^(?:Bcc|Cc):/mi', $headers, $headers);
        self::assertSame([], $email->getBcc());
        self::assertSame([], $email->getCc());
        self::assertCount(1, $email->getTo());

        foreach (['a@', 'ada@example.test, eve@example.test', "ada@example.test\r\nBcc: spam@evil.test", 'Ada <ada@example.test>'] as $address) {
            try {
                Mail::to($address);
                self::fail(\sprintf('"%s" is refused.', $address));
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('isn\'t an email address', $e->getMessage());
            }
        }
    }

    public function testMistakesShowWhenSendingNotLaterInTheWorker(): void
    {
        $mailer = $this->mailer();

        foreach ([
            'a missing text part' => [Mail::to('ada@example.test')->template('@fixture_pages/email/html-only')->subject('Hi'), 'html-only.txt.twig" doesn\'t exist'],
            'no template' => [Mail::to('ada@example.test')->subject('Hi'), 'has no template'],
            'no subject' => [Mail::to('ada@example.test')->template('@fixture_pages/email/hello'), 'has no subject'],
            'a reserved variable' => [$this->hello()->context(['site' => 'x', 'recipient' => 'y', 'message' => 'm', 'url' => 'u']), 'can\'t use "site", "recipient"'],
        ] as $case => [$mail, $message]) {
            try {
                $mailer->send($mail);
                self::fail($case);
            } catch (\LogicException $e) {
                self::assertStringContainsString($message, $e->getMessage(), $case);
            }
        }

        self::assertEmailCount(0);
    }

    public function testWithoutAMailServerAnExtensionIsToldButAccountEmailsAreDroppedAsBefore(): void
    {
        $this->expectException(MailNotConfiguredException::class);

        try {
            // As the tests' transport: null://, which drops emails.
            $container = self::getContainer();
            new Mailer($container->get(Postman::class), new Transports(['null://null']), $container->get(SiteAddress::class))->send($this->hello());
        } finally {
            $user = new User('u1', 'ada@example.test', 'ada', 'Ada', null, [], User::ACTIVE, [], new \DateTimeImmutable(), new \DateTimeImmutable(), null);
            self::getContainer()->get(UserMailer::class)->sendPasswordReset($user, str_repeat('a', 32).'.token');
            self::assertEmailCount(1, message: 'The account email still goes to the transport.');
        }
    }

    /**
     * A newsletter's issue goes through the bulk transport only, with exactly the two headers that let a
     * mail client unsubscribe in one press; without a bulk transport it isn't sent, never through the
     * site's other one.
     */
    public function testBulkEmailGoesOnlyThroughItsOwnTransportWithOneClickUnsubscribe(): void
    {
        $container = self::getContainer();
        $url = 'https://'.$this->configuredHost().'/newsletter/unsubscribe/abc';
        $mailer = static fn (?string $bulk): Mailer => new Mailer($container->get(Postman::class), new Transports(['smtp://smtp.example.test:587'], $bulk), $container->get(SiteAddress::class));

        foreach ([null, 'null://null'] as $bulk) {
            try {
                $mailer($bulk)->send($this->hello()->bulk($url));
                self::fail('Sent without a bulk transport.');
            } catch (MailNotConfiguredException $e) {
                self::assertStringContainsString('MAILER_BULK_DSN', $e->getMessage());
            }
        }
        self::assertEmailCount(0, message: 'Never through the transactional transport.');

        $mailer('smtp://broadcast.example.test:587')->send($this->hello()->bulk($url));
        [$queued, $sent] = self::getMailerEvents();
        $routed = $queued->getMessage();
        \assert($routed instanceof Email);
        self::assertTrue($queued->isQueued());
        self::assertSame('bulk', $routed->getHeaders()->getHeaderBody('X-Transport'), 'Queued for the bulk transport, by name.');
        $email = $sent->getMessage();
        \assert($email instanceof Email);
        self::assertSame('<'.$url.'>', $email->getHeaders()->getHeaderBody('List-Unsubscribe'));
        self::assertSame('List-Unsubscribe=One-Click', $email->getHeaders()->getHeaderBody('List-Unsubscribe-Post'));
        self::assertFalse($email->getHeaders()->has('X-Transport'), 'The transport\'s name stays inside.');

        $this->mailer()->send($this->hello());
        $plain = self::getMailerEvents()[2]->getMessage();
        \assert($plain instanceof Email);
        self::assertFalse($plain->getHeaders()->has('List-Unsubscribe'));
        self::assertFalse($plain->getHeaders()->has('X-Transport'), 'Other email goes through the default transport.');
    }

    public function testABulkEmailsUnsubscribeUrlIsTheSitesOwn(): void
    {
        $host = $this->configuredHost();
        $mailer = new Mailer(self::getContainer()->get(Postman::class), new Transports(['smtp://smtp.example.test:587'], 'smtp://broadcast.example.test:587'), self::getContainer()->get(SiteAddress::class));

        foreach (['https://evil.example/unsubscribe', '/newsletter/unsubscribe/abc', "https://{$host}/u\r\nBcc: x@example.test", "https://{$host}/u>, <mailto:x@example.test", 'javascript://'.$host.'/x', 'http://'.$host.'/newsletter/unsubscribe/abc'] as $url) {
            try {
                $mailer->send($this->hello()->bulk($url));
                self::fail('Accepted: '.$url);
            } catch (\LogicException $e) {
                self::assertStringContainsString('unsubscribe URL', $e->getMessage());
            }
        }
        self::assertEmailCount(0);
    }

    public function testBulkEmailNeedsTheSitesConfiguredAddress(): void
    {
        $container = self::getContainer();
        $unconfigured = new SiteAddress($container->get(RouterInterface::class), $container->get(RequestStack::class), '');
        $renderer = $container->get('twig.mime_body_renderer');
        $postman = new Postman($this->settings, $unconfigured, $container->get(TranslatorInterface::class), $container->get(Environment::class), $renderer, $container->get(MailerInterface::class));

        $this->expectExceptionMessageIsOrContains('Bulk email needs the site\'s address (DEFAULT_URI)');
        $postman->send($this->hello()->bulk('https://'.$this->configuredHost().'/newsletter/unsubscribe/abc'));
    }

    public function testAccountEmailsAreInTheSitesLanguageSubjectAndText(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $this->settings->set('site.locale', 'de');
        $user = new User('u1', 'ada@example.test', 'ada', 'Ada', null, [], User::ACTIVE, [], new \DateTimeImmutable(), new \DateTimeImmutable(), null);

        self::getContainer()->get(UserMailer::class)->sendPasswordReset($user, str_repeat('a', 32).'.token');

        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame($translator->trans('Reset your password', [], 'quire', 'de'), $email->getSubject());
        self::assertStringContainsString($translator->trans('Hello {name},', ['name' => 'Ada'], 'quire', 'de'), (string) $email->getTextBody());
        self::assertStringContainsString($translator->trans('Hello {name},', ['name' => 'Ada'], 'quire', 'de'), (string) $email->getHtmlBody());
    }

    public function testAThemesLayoutWrapsExtensionsEmailsAndASiteCanReplaceThem(): void
    {
        $directory = sys_get_temp_dir().'/quire-mail-'.bin2hex(random_bytes(4));
        mkdir($directory.'/email', 0o777, true);
        mkdir($directory.'/extension/email', 0o777, true);
        file_put_contents($directory.'/email/layout.html.twig', '<div class="theme-layout">{% block body %}{% endblock %}</div>');
        file_put_contents($directory.'/email/layout.txt.twig', "{% block body %}{% endblock %}\n\n\n-- The theme's signature\n");
        file_put_contents($directory.'/extension/email/hello.txt.twig', "{% extends 'email/layout.txt.twig' %}\n{% block body %}The site's own text{% endblock %}\n");

        try {
            $loader = $this->filesystemLoader();
            $loader->prependPath($directory);
            $loader->prependPath($directory.'/extension', 'fixture_pages');

            $this->mailer()->send($this->hello());

            $email = self::getMailerMessage();
            self::assertInstanceOf(Email::class, $email);
            self::assertStringContainsString('<div class="theme-layout">', (string) $email->getHtmlBody(), 'The extension\'s own HTML, in the theme\'s layout.');
            self::assertStringContainsString('Hello Ada,', (string) $email->getHtmlBody());
            self::assertSame("The site's own text\n\n-- The theme's signature\n", $email->getTextBody(), 'The replaced text part, with the theme\'s signature.');
        } finally {
            array_map(unlink(...), [$directory.'/email/layout.html.twig', $directory.'/email/layout.txt.twig', $directory.'/extension/email/hello.txt.twig']);
            rmdir($directory.'/extension/email');
            rmdir($directory.'/extension');
            rmdir($directory.'/email');
            rmdir($directory);
        }
    }

    private function hello(): Mail
    {
        return Mail::to('ada@example.test', 'Ada')
            ->template('@fixture_pages/email/hello')
            ->subject('Reset your password', domain: 'quire')
            ->context(['message' => 'Hi', 'url' => 'https://example.test/']);
    }

    /**
     * The mailer, as on a site with a mail server: the tests' transport drops emails, but they're logged.
     */
    private function mailer(): Mailer
    {
        $container = self::getContainer();

        return new Mailer($container->get(Postman::class), new Transports(['smtp://smtp.example.test:587']), $container->get(SiteAddress::class));
    }

    private function postman(MailerInterface $mailer): Postman
    {
        $container = self::getContainer();
        $renderer = $container->get('twig.mime_body_renderer');

        return new Postman($this->settings, $container->get(SiteAddress::class), $container->get(TranslatorInterface::class), $container->get(Environment::class), $renderer, $mailer);
    }

    private function configuredHost(): string
    {
        $host = parse_url((string) self::getContainer()->get(SiteAddress::class)->configured(), \PHP_URL_HOST);
        self::assertIsString($host);

        return $host;
    }

    private function filesystemLoader(): FilesystemLoader
    {
        $loader = self::getContainer()->get(Environment::class)->getLoader();
        $loaders = $loader instanceof ChainLoader ? $loader->getLoaders() : [$loader];

        foreach ($loaders as $candidate) {
            if ($candidate instanceof FilesystemLoader) {
                return $candidate;
            }
        }

        self::fail('Twig has no filesystem loader.');
    }
}
