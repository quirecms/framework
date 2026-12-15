<?php

declare(strict_types=1);

namespace Quire\Seo\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Quire\Http\SiteAddress;
use Quire\Seo\Internal\Http\RobotsController;
use Quire\Seo\Internal\Robots;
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
        $controller = new RobotsController($address, new Robots($address, $this->service(Settings::class)));

        foreach (['localhost', 'jane.203-0-113-7.sslip.io'] as $host) {
            $request = Request::create('http://'.$host.'/robots.txt');
            self::assertSame("User-agent: *\nDisallow:\n", $controller($request)->getContent(), $host);
        }
    }

    /**
     * Saying "search engines stay away" wrongly, or not saying it, costs a launch: only when it's certain.
     */
    #[DataProvider('rulesAndWhetherTheyKeepEveryoneAway')]
    public function testWhetherTheRulesKeepEveryoneAway(string $rules, bool $away): void
    {
        $this->setSetting(SeoSettings::ROBOTS_RULES, $rules);
        $settings = $this->service(Settings::class);
        $router = $this->service(RouterInterface::class);
        $requests = $this->service(RequestStack::class);

        self::assertSame($away, new Robots(new SiteAddress($router, $requests, 'https://example.com'), $settings)->keepsEveryoneAway());
        $unset = new Robots(new SiteAddress($router, $requests, ''), $settings);
        self::assertFalse($unset->keepsEveryoneAway(), 'Without an address everything is allowed, whatever the rules say.');
        self::assertSame(Robots::EVERYTHING, $unset->rules());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function rulesAndWhetherTheyKeepEveryoneAway(): iterable
    {
        yield 'none' => ['', false];
        yield 'everyone' => ["User-agent: *\nDisallow: /", true];
        yield 'however it\'s written' => ["# Not yet\nuser-agent : *  # all\nDISALLOW:/ # everything", true];
        yield 'with a wildcard' => ["User-agent: *\nDisallow: /*", true];
        yield 'part of the site' => ["User-agent: *\nDisallow: /drafts/", false];
        yield 'nothing' => ["User-agent: *\nDisallow:", false];
        yield 'one crawler' => ["User-agent: GPTBot\nDisallow: /", false];
        yield 'everyone but one crawler' => ["User-agent: *\nDisallow: /\n\nUser-agent: Googlebot\nDisallow:", false];
        yield 'with something allowed' => ["User-agent: *\nDisallow: /\nAllow: /press/", false];
        yield 'an Allow that allows nothing' => ["User-agent: *\nAllow:\nDisallow: /", true];
    }

    private function robots(string $host): string
    {
        $this->client->request('GET', '/robots.txt', server: ['HTTP_HOST' => $host]);
        self::assertResponseIsSuccessful();

        return (string) $this->client->getResponse()->getContent();
    }
}
