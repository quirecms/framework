<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Quire\Admin\Security\SignInDestination;
use Quire\Permission\Permissions;
use Quire\Routing\ExtensionRouteLoader;
use Quire\Testing\AdminTestCase;
use Quire\User\User;
use Quire\User\UserRepository;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Signing in leads to the page that asked for it, otherwise to the admin for those who may use it.
 */
final class SignInDestinationTest extends AdminTestCase
{
    #[DataProvider('destinations')]
    public function testWhoMayUseTheAdminLandsInIt(string $role, string $destination): void
    {
        $this->submitSignIn($role);

        self::assertResponseRedirects($destination);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function destinations(): iterable
    {
        yield 'an admin' => ['admin', '/admin'];
        yield 'an editor' => ['editor', '/admin'];
        yield 'a member' => ['member', '/'];
    }

    public function testEveryAddressOfTheSiteLeadsToTheAdmin(): void
    {
        $this->client->setServerParameter('HTTP_HOST', 'www.example.com:8443');
        $this->client->setServerParameter('HTTPS', 'on');

        $this->submitSignIn('editor');

        self::assertResponseRedirects('/admin');
    }

    public function testTheAbilityDecidesNotTheRole(): void
    {
        $this->service(Permissions::class)->grant('member', ['quire.admin.access']);

        $this->submitSignIn('member');

        self::assertResponseRedirects('/admin');
    }

    public function testThePageThatAskedComesFirst(): void
    {
        $this->client->request('GET', '/admin/preferences?from=mail');
        self::assertResponseRedirects('http://localhost/login');

        $this->submitSignIn('editor');

        self::assertResponseRedirects('http://localhost/admin/preferences?from=mail');
    }

    public function testAHomePageThatAskedComesFirstToo(): void
    {
        $permissions = $this->service(Permissions::class);
        $permissions->revoke('guest', ['content.post.view']);
        $permissions->grant('member', ['content.post.view']);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('http://localhost/login', message: 'A members-only home page.');

        $this->submitSignIn('editor');

        self::assertResponseRedirects('http://localhost/');
    }

    public function testALinksNextPageComesFirst(): void
    {
        $this->submitSignIn('editor', next: '/about');
        self::assertResponseRedirects('/about');

        $this->client->restart();
        $this->submitSignIn('editor', next: '/');
        self::assertResponseRedirects('/');
    }

    public function testAMistypedPasswordKeepsTheDestination(): void
    {
        $this->client->request('GET', '/admin/preferences');
        $this->submitSignIn('editor', password: 'wrong');
        self::assertResponseRedirects('http://localhost/login');

        $this->submitSignIn('editor');
        self::assertResponseRedirects('http://localhost/admin/preferences');

        $this->client->restart();
        $this->submitSignIn('editor', password: 'wrong');
        $this->submitSignIn('editor');
        self::assertResponseRedirects('/admin');
    }

    #[DataProvider('otherSignIns')]
    public function testOnlyQuiresHomePageIsReplaced(string $target, bool $quireRoute, string $expected): void
    {
        $editor = $this->createUser('Grace', ['editor']);
        $request = Request::create('http://localhost/sso', 'GET');
        $request->attributes->set(ExtensionRouteLoader::QUIRE_ROUTE, $quireRoute);
        $event = new LoginSuccessEvent(
            self::createStub(AuthenticatorInterface::class),
            new SelfValidatingPassport(new UserBadge($editor->id, static fn (): User => $editor)),
            new UsernamePasswordToken($editor, 'main', $editor->getRoles()),
            $request,
            new RedirectResponse($target),
            'main',
        );

        $this->service(SignInDestination::class)->lead($event);

        self::assertInstanceOf(RedirectResponse::class, $event->getResponse());
        self::assertSame($expected, $event->getResponse()->getTargetUrl());
    }

    /**
     * @return iterable<string, array{string, bool, string}>
     */
    public static function otherSignIns(): iterable
    {
        yield 'single sign-on that leads home' => ['/', true, '/admin'];
        yield 'the same, as a whole address' => ['http://localhost/', true, '/admin'];
        yield 'a page the application chose' => ['/dashboard', true, '/dashboard'];
        yield 'the application\'s own sign-in' => ['/', false, '/'];
    }

    public function testAnApplicationsOwnFirewallKeepsItsSessionUnread(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('http://localhost/api/orders', 'GET');
        $request->setSession($session);
        $requests = $this->service(RequestStack::class);
        $requests->push($request);

        try {
            $this->service(SignInDestination::class)->remember();
            self::assertFalse($session->isStarted(), 'A stateless API stays stateless, also when it refuses a sign-in.');

            // The same request on Quire's own route does read it
            $request->attributes->set(ExtensionRouteLoader::QUIRE_ROUTE, true);
            $this->service(SignInDestination::class)->remember();
            self::assertTrue($session->isStarted());
        } finally {
            $requests->pop();
        }
    }

    private function submitSignIn(string $role, ?string $next = null, string $password = self::PASSWORD): void
    {
        $username = 'signs-in-'.$role;

        if (null === $this->service(UserRepository::class)->findByUsername($username)) {
            $this->createUser(ucfirst($role), [$role], username: $username);
        }

        $page = $this->client->request('GET', '/login'.(null === $next ? '' : '?next='.urlencode($next)));
        $this->client->submit($page->selectButton('Sign in')->form(['_username' => $username, '_password' => $password]));
    }
}
