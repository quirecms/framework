<?php

declare(strict_types=1);

namespace Quire\Tests\Http;

use PHPUnit\Framework\TestCase;
use Quire\Http\SiteAddress;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Loader\ClosureLoader;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router;

/**
 * The site's address: the configured one names the site's own host; links sent away may also use the
 * request's host, but only when the application trusts its hosts.
 */
final class SiteAddressTest extends TestCase
{
    private Router $router;

    private RequestStack $requests;

    #[\Override]
    protected function setUp(): void
    {
        $routes = new RouteCollection();
        $routes->add('home', new Route('/'));
        $routes->add('reset', new Route('/reset/{token}'));
        $this->router = new Router(new ClosureLoader(), static fn (): RouteCollection => $routes);
        // As a request from a visitor who named another host
        $this->router->setContext(new RequestContext('', 'GET', 'evil.test', 'https'));
        $this->requests = new RequestStack();
        $this->requests->push(Request::create('https://evil.test/'));
    }

    #[\Override]
    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);
    }

    public function testTheConfiguredAddress(): void
    {
        $address = $this->address('https://example.com');

        self::assertSame('https://example.com', $address->configured());
        self::assertSame('https://example.com/reset/abc', $address->generate('reset', ['token' => 'abc']));
        self::assertSame('https://example.com/reset/abc', $address->generateLink('reset', ['token' => 'abc']));
        self::assertSame('evil.test', $this->router->getContext()->getHost(), 'The request\'s context is put back.');
        self::assertTrue($address->isConfiguredHost(Request::create('https://EXAMPLE.com/robots.txt')));
        self::assertFalse($address->isConfiguredHost(Request::create('https://www.example.com/robots.txt')));
        self::assertFalse($address->isConfiguredHost(Request::create('https://evil.test/robots.txt')));
    }

    public function testAPortAndAPath(): void
    {
        self::assertSame('https://quire.localhost:8443', $this->address('https://quire.localhost:8443')->configured());
        self::assertSame('http://example.com/cms', $this->address('http://example.com/cms/')->configured());
        self::assertSame('http://example.com/cms/', $this->address('http://example.com/cms')->generate('home'));
        self::assertSame('https://example.com', $this->address('https://example.com:443')->configured());
    }

    public function testWithoutOne(): void
    {
        $address = $this->address('');

        self::assertNull($address->configured());
        self::assertFalse($address->isConfiguredHost(Request::create('https://evil.test/')));
        self::assertSame('https://evil.test/', $address->generate('home'), 'Pages name the request\'s host, as before.');
        self::assertNull($address->linkContext());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Emails link to the site, so set its address');
        $address->generateLink('reset', ['token' => 'abc']);
    }

    public function testLinksMayUseATrustedRequestHost(): void
    {
        Request::setTrustedHosts(['^example\.com$']);
        $this->requests->pop();
        $this->requests->push(Request::create('https://example.com/'));
        $address = $this->address('');

        self::assertSame('https://example.com/reset/abc', $address->generateLink('reset', ['token' => 'abc']));
        self::assertNull($address->configured(), 'Never the site\'s own host for search engines.');
    }

    private function address(string $configured): SiteAddress
    {
        return new SiteAddress($this->router, $this->requests, $configured);
    }
}
