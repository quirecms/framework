<?php

declare(strict_types=1);

namespace Quire\Seo\Tests;

use Quire\Http\SiteAddress;
use Quire\Seo\Internal\Http\RobotsController;
use Quire\Seo\SeoSettings;
use Quire\Settings\Exception\InvalidSettingValueException;
use Quire\Settings\Settings;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;

/**
 * /robots.txt by the host it's asked on: the site's own address (http://localhost in tests) gets the
 * site's rules and the sitemap; any other name of the site is kept out of search engines.
 */
final class RobotsTest extends ExtensionTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-seo'];

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testEverythingAllowedAndTheSitemapOnTheSitesAddress(): void
    {
        self::assertSame("User-agent: *\nDisallow:\n\nSitemap: http://localhost/sitemap.xml\n", $this->robots('localhost'));
        $response = $this->client->getResponse();
        self::assertSame('text/plain; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertContains('Host', $response->getVary());
        self::assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
    }

    public function testTheSitesOwnRules(): void
    {
        $this->setSetting(SeoSettings::ROBOTS_RULES, "User-agent: *\r\nDisallow: /drafts/\r\n\r\nUser-agent: GPTBot\r\nDisallow: /\r\n");

        self::assertSame("User-agent: *\nDisallow: /drafts/\n\nUser-agent: GPTBot\nDisallow: /\n\nSitemap: http://localhost/sitemap.xml\n", $this->robots('localhost'));
    }

    public function testRulesThatArentValidAreRefused(): void
    {
        $this->expectException(InvalidSettingValueException::class);
        $this->expectExceptionMessageIsOrContains('leave out "Sitemap:"');

        $this->setSetting(SeoSettings::ROBOTS_RULES, "User-agent: *\nSitemap: https://evil.test/sitemap.xml");
    }

    /**
     * A server's own name for the site, or a staging copy: search engines don't find the site twice.
     */
    public function testAnyOtherNameOfTheSiteIsKeptOut(): void
    {
        $this->setSetting(SeoSettings::ROBOTS_RULES, "User-agent: *\nAllow: /");

        foreach (['www.localhost', 'jane.203-0-113-7.sslip.io', 'evil.test'] as $host) {
            self::assertSame("User-agent: *\nDisallow: /\n", $this->robots($host), $host);
        }

        self::assertStringContainsString('Sitemap:', $this->robots('LOCALHOST'), 'Host names are case-insensitive.');
    }

    /**
     * A site that didn't set its address stays in search engines (never "Disallow: /"), without a
     * sitemap, which needs the address.
     */
    public function testWithoutTheSitesAddress(): void
    {
        $address = new SiteAddress($this->service(RouterInterface::class), $this->service(RequestStack::class), '');
        $controller = new RobotsController($address, $this->service(Settings::class));

        foreach (['localhost', 'jane.203-0-113-7.sslip.io'] as $host) {
            $request = Request::create('http://'.$host.'/robots.txt');
            self::assertSame("User-agent: *\nDisallow:\n", $controller($request)->getContent(), $host);
        }
    }

    private function robots(string $host): string
    {
        $this->client->request('GET', '/robots.txt', server: ['HTTP_HOST' => $host]);
        self::assertResponseIsSuccessful();

        return (string) $this->client->getResponse()->getContent();
    }
}
