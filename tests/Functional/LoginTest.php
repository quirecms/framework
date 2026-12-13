<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Doctrine\DBAL\Connection;
use Quire\Settings\Settings;
use Quire\User\CreateUser;
use Quire\User\Event\UserLoggedIn;
use Quire\User\Event\UserLoggedOut;
use Quire\User\Event\UserLoggingIn;
use Quire\User\User;
use Quire\User\UserRepository;
use Quire\User\UserWriter;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Signing in and out on Quire's sign-in page, with the firewall of config/packages/security.yaml.
 */
final class LoginTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const string PASSWORD = 'correct horse';

    private KernelBrowser $client;

    private Connection $connection;

    private UserWriter $writer;

    /** @var list<object> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->writer = self::getContainer()->get(UserWriter::class);
        // Failed attempts of earlier tests would add up to a lock-out.
        self::getContainer()->get('cache.rate_limiter')->clear();

        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        foreach ([UserLoggingIn::class, UserLoggedIn::class, UserLoggedOut::class] as $event) {
            $dispatcher->addListener($event, function (object $event): void {
                $this->events[] = $event;
            });
        }
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testTheSignInPageIsAccessibleAndNeitherCachedNorFramed(): void
    {
        $crawler = $this->client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('main h1', 'Sign in to Quire');
        self::assertSame('username', $crawler->filter('label[for=username] + input#username')->attr('autocomplete'));
        self::assertSame('current-password', $crawler->filter('label[for=password] + .quire-account-password > input#password')->attr('autocomplete'), 'The field and its "Show" together, after its label.');
        self::assertNotEmpty($crawler->filter('input[name=_csrf_token]')->attr('value'));
        self::assertSelectorTextSame('.quire-sign-in-options a.fixture-login', 'Continue with Fixture', 'Extensions add ways to sign in.');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertStringEndsWith("form-action 'self'; frame-ancestors 'none'", (string) $this->client->getResponse()->headers->get('Content-Security-Policy'), 'Never in a frame (see CspTest).');
        self::assertResponseHeaderSame('X-Frame-Options', 'DENY');
    }

    public function testAPasswordCanBeShownWithJavaScriptAndStaysAPlainFieldWithout(): void
    {
        $crawler = $this->client->request('GET', '/login');

        $toggle = $crawler->filter('input#password + button[data-quire-password-toggle]');
        self::assertCount(1, $toggle, 'A button right after the field.');
        self::assertSame('button', $toggle->attr('type'), 'It never submits the form.');
        self::assertSame('password', $toggle->attr('aria-controls'));
        self::assertNull($toggle->attr('aria-pressed'), 'It says what it does next instead: no pressed state, which would say it twice.');
        self::assertSame(['Show password', 'Show', 'Hide', 'Hide password'], [$toggle->attr('aria-label'), $toggle->text(), $toggle->attr('data-hide'), $toggle->attr('data-hide-label')]);
        self::assertSame(['none', 'false'], [$crawler->filter('input#username')->attr('autocapitalize'), $crawler->filter('input#username')->attr('spellcheck')], 'A username is typed as it is.');
        self::assertNotNull($toggle->attr('hidden'), 'Hidden until its script runs: without JavaScript, a plain password field.');
        self::assertSame(['_password', 'current-password'], [$crawler->filter('input#password')->attr('name'), $crawler->filter('input#password')->attr('autocomplete')], 'The field is as it was.');
        self::assertSame(['false', 'none', 'off'], [$crawler->filter('input#password')->attr('spellcheck'), $crawler->filter('input#password')->attr('autocapitalize'), $crawler->filter('input#password')->attr('autocorrect')], 'Shown as text, it\'s never sent to a spell checker\'s service.');

        $script = (string) $crawler->filter('script[type=module][src*="show-password"]')->attr('src');
        self::assertMatchesRegularExpression('#^/assets/quire/show-password-[\w-]+\.js$#', $script, 'A file of the site, versioned (no inline script).');
    }

    public function testAFailedSignInMarksItsFields(): void
    {
        $this->signIn('nobody@example.com', 'wrong password');
        $crawler = $this->client->followRedirect();

        foreach (['username', 'password'] as $field) {
            self::assertSame('true', $crawler->filter('input#'.$field)->attr('aria-invalid'), $field);
            self::assertSame('sign-in-error', $crawler->filter('input#'.$field)->attr('aria-describedby'), $field);
        }
        self::assertNull($this->client->request('GET', '/login')->filter('input#password')->attr('aria-invalid'), 'Not before an attempt.');
    }

    public function testSigningInAndOut(): void
    {
        $ada = $this->user('ada');

        $this->signIn('ada@example.com', self::PASSWORD);
        self::assertResponseRedirects('/');
        self::assertSame('ada', $this->whoAmI());
        self::assertNotNull(self::getContainer()->get(UserRepository::class)->find($ada->id)?->lastLoginAt);
        self::assertSame([UserLoggingIn::class, UserLoggedIn::class], array_map(static fn (object $event): string => $event::class, $this->events));

        $crawler = $this->client->request('GET', '/login');
        self::assertSelectorTextSame('main h1', 'You’re signed in');
        self::assertSelectorTextSame('main .quire-account-ok', 'As Ada, on this device.');
        $this->client->click($crawler->selectLink('Sign out')->link());
        self::assertResponseRedirects('/');
        self::assertSame('anonymous', $this->whoAmI());
        self::assertInstanceOf(UserLoggedOut::class, end($this->events));
    }

    public function testFailuresDontRevealWhetherAnAccountExists(): void
    {
        $this->user('ada');

        foreach (['ada@example.com', 'nobody@example.com'] as $username) {
            $this->signIn($username, 'wrong password');
            $crawler = $this->client->followRedirect();

            self::assertSelectorTextSame('.quire-account-error', 'The email, username or password is wrong. Check them and try again.', $username);
            self::assertSame($username, $crawler->filter('input#username')->attr('value'), 'What was typed is kept.');
        }
    }

    public function testOnlySomeoneWithThePasswordLearnsThatAnAccountIsSuspended(): void
    {
        $this->writer->suspend($this->user('grace')->id);

        $this->signIn('grace', 'wrong password');
        $this->client->followRedirect();
        self::assertSelectorTextSame('.quire-account-error', 'The email, username or password is wrong. Check them and try again.');

        $this->signIn('grace', self::PASSWORD);
        $this->client->followRedirect();
        self::assertSelectorTextSame('.quire-account-error', 'This account is suspended.');
        self::assertSame('anonymous', $this->whoAmI());
    }

    public function testTheFormNeedsItsCsrfToken(): void
    {
        $this->user('ada');

        $this->client->request('POST', '/login', ['_username' => 'ada', '_password' => self::PASSWORD]);
        $this->client->followRedirect();

        self::assertSelectorTextSame('.quire-account-error', 'Invalid CSRF token.');
        self::assertSame('anonymous', $this->whoAmI());
    }

    public function testRepeatedFailuresAreThrottled(): void
    {
        $this->user('edsger');

        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->signIn('edsger', 'wrong password '.$attempt);
        }

        $this->signIn('edsger', self::PASSWORD);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.quire-account-error', 'Too many failed login attempts');
        self::assertSame('anonymous', $this->whoAmI());
    }

    public function testRememberMeKeepsTheUserSignedInUntilThePasswordChanges(): void
    {
        $ada = $this->user('ada');
        $this->signIn('ada', self::PASSWORD, ['_remember_me' => 'on']);
        $remember = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertInstanceOf(Cookie::class, $remember);
        self::assertIsInt($this->client->getRequest()->getSession()->get('quire.confirmed_at'), 'Signing in confirms it\'s them…');

        // A new visit: the session is gone, the cookie is still there.
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($remember);
        self::assertSame('ada', $this->whoAmI());
        self::assertNull($this->client->getRequest()->getSession()->get('quire.confirmed_at'), '…the cookie, which may be stolen, doesn\'t.');

        $this->writer->changePassword($ada->id, 'another password');
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($remember);
        self::assertSame('anonymous', $this->whoAmI());
    }

    public function testTheKeptCookieExpiresBySystemTimeWhateverTheSitesClock(): void
    {
        // A development site moved to another date: the browser keeps cookies by its own time
        self::mockTime(new \DateTimeImmutable('2020-01-01 12:00:00+00:00'));
        $this->user('ada');
        $this->signIn('ada', self::PASSWORD, ['_remember_me' => 'on']);

        $remember = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertInstanceOf(Cookie::class, $remember, 'Expired before it was set.');
        self::assertGreaterThan(time() + 86400, (int) $remember->getExpiresTime());
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($remember);
        self::assertSame('ada', $this->whoAmI(), 'Accepted back.');
    }

    public function testReturnsToTheRequestedPageButNeverToAnotherSite(): void
    {
        $this->user('ada');

        $crawler = $this->client->request('GET', '/login?next=/about');
        self::assertSame('/about', $crawler->filter('input[name=_target_path]')->attr('value'));
        $this->client->submit($crawler->selectButton('Sign in')->form(['_username' => 'ada', '_password' => self::PASSWORD]));
        self::assertResponseRedirects('/about');

        foreach (['https://evil.example/', '//evil.example/'] as $target) {
            $this->client->request('GET', '/login?next='.urlencode($target));
            self::assertSelectorNotExists('input[name=_target_path]', $target);

            $this->client->restart();
            $this->signIn('ada', self::PASSWORD, ['_target_path' => $target]);
            self::assertResponseRedirects();
            self::assertSame('localhost', parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_HOST), 'Even when posted directly: '.$target);
        }
    }

    public function testExtensionsCanRefuseASignIn(): void
    {
        $this->user('ada');
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(UserLoggingIn::class, static function (UserLoggingIn $event): void {
            $event->cancel('Only admins can sign in during maintenance.');
        });

        $this->signIn('ada', self::PASSWORD);
        $this->client->followRedirect();

        self::assertSelectorTextSame('.quire-account-error', 'Only admins can sign in during maintenance.');
        self::assertSame('anonymous', $this->whoAmI());
    }

    public function testPasswordSignInCanBeTurnedOff(): void
    {
        $this->user('ada');
        self::getContainer()->get(Settings::class)->set('quire.auth.password_login', false);

        $this->client->request('GET', '/login');
        self::assertSelectorNotExists('input[name=_password]');
        self::assertSelectorExists('.quire-sign-in-options a.fixture-login', 'Other ways to sign in stay.');

        $this->client->request('POST', '/login', ['_username' => 'ada', '_password' => self::PASSWORD, '_csrf_token' => 'irrelevant']);
        $this->client->followRedirect();
        self::assertSelectorTextSame('.quire-account-error', 'Signing in with a password is turned off.');
        self::assertSame('anonymous', $this->whoAmI());
    }

    public function testTheSignInPageSpeaksTheSitesLanguage(): void
    {
        self::getContainer()->get(Settings::class)->set('site.locale', 'de');

        $this->client->request('GET', '/login');

        self::assertSelectorTextSame('main h1', 'Bei Quire anmelden');
        self::assertSelectorTextSame('label[for=username]', 'E-Mail oder Benutzername');
    }

    private function user(string $name): User
    {
        return $this->writer->create(new CreateUser(ucfirst($name), $name.'@example.com', password: self::PASSWORD));
    }

    /**
     * @param array<string, string> $extra
     */
    private function signIn(string $username, string $password, array $extra = []): void
    {
        $crawler = $this->client->request('GET', '/login');
        $token = (string) $crawler->filter('input[name=_csrf_token]')->attr('value');
        $this->client->request('POST', '/login', ['_username' => $username, '_password' => $password, '_csrf_token' => $token, ...$extra]);
    }

    private function whoAmI(): string
    {
        $this->client->request('GET', '/_fixture/whoami');

        return (string) $this->client->getResponse()->getContent();
    }
}
