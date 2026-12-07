<?php

declare(strict_types=1);

namespace Quire\Newsletter\Tests;

use Psr\Cache\CacheItemPoolInterface;
use Quire\Http\SiteAddress;
use Quire\Mail\Internal\Transports;
use Quire\Newsletter\Internal\SignupForm;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\RouterInterface;

abstract class NewsletterTestCase extends ExtensionTestCase
{
    use ClockSensitiveTrait;

    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-media', 'quire-fixture-pages', 'quire-fixture-media', 'quire-forms', 'quire-fixture-forms', 'quire-newsletter', 'quire-fixture-newsletter'];

    protected MockClock $clock;

    /** @var list<Email> Mails sent by the jobs run so far: a request resets what the mailer logged */
    protected array $sent = [];

    private int $addresses = 0;

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The limits count real time, in the cache: start from none
        $this->service(CacheItemPoolInterface::class)->clear();
        $clock = self::mockTime(new \DateTimeImmutable('2026-12-10 10:00:00+00:00'));
        \assert($clock instanceof MockClock);
        $this->clock = $clock;
        // A real site's address is https: bulk email's unsubscribe links must be
        $container = self::getContainer();
        $container->set(SiteAddress::class, new SiteAddress($container->get(RouterInterface::class), $container->get(RequestStack::class), 'https://localhost'));
        self::getContainer()->set(Transports::class, new Transports(['smtp://smtp.example.test:587'], $this->bulkTransport()));
    }

    /**
     * The bulk transport the site has, if any.
     */
    protected function bulkTransport(): ?string
    {
        return null;
    }

    /**
     * Signs an address up from the footer, as a browser does.
     *
     * @param array<string, string> $overrides
     * @param array<string, string> $server
     */
    protected function signUp(string $email, array $overrides = [], ?array $server = null, string $source = 'footer'): Crawler
    {
        // Each from an address of its own on the network, unless it says: the guard's limit is per address
        $server ??= ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'REMOTE_ADDR' => $this->address()];

        $form = new Crawler($this->service(SignupForm::class)->render($source));
        $this->clock->modify('+5 seconds');

        return $this->client->request('POST', '/newsletter', [
            'token' => (string) $form->filter('input[name="token"]')->attr('value'),
            'source' => $source,
            'email' => $email,
            'website' => '',
            ...$overrides,
        ], [], $server);
    }

    /**
     * A network address no other request of the test used.
     */
    protected function address(): string
    {
        return '192.0.2.'.(++$this->addresses);
    }

    /**
     * Runs the queued jobs, keeping the mails they send.
     */
    protected function jobs(): void
    {
        $this->runJobs();

        foreach (self::getMailerMessages() as $mail) {
            if ($mail instanceof Email && !\in_array($mail, $this->sent, true)) {
                $this->sent[] = $mail;
            }
        }
    }

    /**
     * @phpstan-impure
     *
     * @return list<Email>
     */
    protected function mails(): array
    {
        return $this->sent;
    }

    /**
     * The confirm link in a mail, as a path.
     */
    protected function confirmLink(Email $mail): string
    {
        \assert(1 === preg_match('~https?://[^/\s"]+(/newsletter/confirm/[A-Za-z0-9_.-]+)~', (string) $mail->getTextBody(), $match));

        return $match[1];
    }

    /**
     * @phpstan-impure
     */
    protected function statusOf(string $email): ?string
    {
        $status = $this->connection()->fetchOne('SELECT status FROM quire.newsletter_subscriber WHERE email = ?', [$email]);

        return \is_string($status) ? $status : null;
    }

    /**
     * The page's text without the address it echoes.
     */
    protected function answer(string $email): string
    {
        return str_replace($email, '…', (string) $this->client->getResponse()->getContent());
    }

    /**
     * The minute between two signups of an address, passed: it's real time, kept in the cache.
     */
    protected function resend(string $email): void
    {
        $key = hash_hmac('sha256', 'quire-newsletter|'.$email, self::getContainer()->getParameter('kernel.secret'));
        // The rate limiter keeps a state under the SHA-1 of its ID and key
        $this->service(CacheItemPoolInterface::class)->deleteItem(sha1('quire_newsletter_resend-'.$key));
    }

    /**
     * An address on the list, as if it had confirmed.
     */
    protected function subscribed(string $email, string $confirmed = '2026-12-01 10:05:00+00'): string
    {
        $id = $this->connection()->fetchOne("INSERT INTO quire.newsletter_subscriber (email, status, source, wording, created_at, confirmed_at) VALUES (?, 'subscribed', 'footer', 'x', '2026-12-01 10:00:00+00', ?) RETURNING id", [$email, $confirmed]);
        \assert(\is_string($id));

        return $id;
    }

    /**
     * The path of a mail's unsubscribe link, from the header mail clients use.
     */
    protected function unsubscribeLink(Email $mail): string
    {
        \assert(1 === preg_match('~^<https://[^/>]+(/newsletter/unsubscribe/[A-Za-z0-9_.-]+)>$~', (string) $mail->getHeaders()->get('List-Unsubscribe')?->getBodyAsString(), $match));

        return $match[1];
    }
}
