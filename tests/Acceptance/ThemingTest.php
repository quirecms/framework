<?php

declare(strict_types=1);

namespace App\Tests\Acceptance;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\Content\Command\CreateContent;
use Quire\Content\ContentWriter;
use Quire\Content\Status;
use Quire\Testing\TestInstallation;
use Quire\Testing\TestKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Milestone 3 ("theming") end to end: a child theme overrides one template of the default theme, and an
 * extension adds its part to content.after_body in both, without knowing either.
 */
final class ThemingTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function provideThemes(): iterable
    {
        yield 'the default theme' => ['quire-theme-default'];
        yield 'a child of the default theme' => ['quire-fixture-default-child'];
        yield 'a child that replaces blocks of its layout' => ['quire-fixture-default-blocks'];
        yield 'a child with a look of its own' => ['quire-fixture-default-own-look'];
    }

    #[DataProvider('provideThemes')]
    public function testAnExtensionAddsToEveryTheme(string $theme): void
    {
        [$post, $home] = $this->pages($theme);

        self::assertSame('Thanks for reading "Hello world"', $post->filter('article.qd-entry .fixture-after-body')->text(), 'The fixture extension\'s fragment, after the body.');
        self::assertSame('Like "Hello world"', $post->filter('article.qd-entry .fixture-likes')->text(), 'And its second fragment, by priority.');
        self::assertCount(1, $post->filter('.skip-link'), 'The default theme\'s layout.');
        self::assertCount(1, $home->filter('main .qd-lead'), 'The default theme\'s list: the newest post leads.');
    }

    public function testTheChildThemeOverridesOneTemplate(): void
    {
        [$childPost, $childHome] = $this->pages('quire-fixture-default-child');
        [$defaultPost, $defaultHome] = $this->pages('quire-theme-default');

        self::assertSame('Read by the child theme', $childPost->filter('main .child-banner')->text());
        self::assertCount(0, $defaultPost->filter('.child-banner'));
        $classes = static fn (Crawler $page): array => explode(' ', (string) $page->filter('body')->attr('class'));
        self::assertSame([...$classes($defaultPost), 'child-post'], $classes($childPost), 'The child marks its page with body_class, after the default theme\'s own classes.');
        self::assertNotContains('', $classes($defaultPost), 'Without body_class, no stray space.');
        self::assertSame('light dark', $defaultPost->filter('meta[name=color-scheme]')->attr('content'), 'The default theme follows the reader\'s setting.');
        self::assertNull($defaultPost->filter('html')->attr('class'));
        self::assertSame($defaultHome->filter('main')->html(), $childHome->filter('main')->html(), 'Everything else is the default theme\'s.');
    }

    public function testAChildReplacesPartsOfTheLayoutAndKeepsTheRest(): void
    {
        [$post] = $this->pages('quire-fixture-default-blocks', withPage: true);

        self::assertSame('Acme Ltd', $post->filter('header.qd-masthead .fixture-brand')->text(), 'Its own brand, in the default theme\'s masthead.');
        self::assertCount(0, $post->filter('.qd-brand'), 'Instead of the default one.');
        self::assertSame(['About'], $post->filter('header .qd-site-nav a')->each(static fn (Crawler $link): string => $link->text()), 'The navigation stays.');
        self::assertSame(['About'], $post->filter('footer .qd-grid a[href="/about"]')->each(static fn (Crawler $link): string => $link->text()), 'And so does the footer\'s, which reads the same navigation.');
        self::assertSame('© Acme Ltd · Reg. 123', $post->filter('footer .qd-base .fixture-legal')->text(), 'Its own footer line.');
        self::assertCount(1, $post->filter('footer .qd-base .qd-runs'), 'With the parent\'s through parent().');
        self::assertCount(1, $post->filter('.skip-link'), 'The rest is the default theme\'s.');
        self::assertSame(['/acme.svg'], $post->filter('link[rel=icon]')->each(static fn (Crawler $link): ?string => $link->attr('href')), 'Its own icon, and not the parent\'s beside it.');
        self::assertSame('light', $post->filter('meta[name=color-scheme]')->attr('content'), 'A light-only design asks the browser for no dark colors.');
        self::assertSame('qd-light', $post->filter('html')->attr('class'), 'Nor the default theme\'s own.');
    }

    public function testAChildWithALookOfItsOwnKeepsTheTemplatesButNotTheStylesheet(): void
    {
        [$post] = $this->pages('quire-fixture-default-own-look');
        [$defaultPost] = $this->pages('quire-theme-default');
        $stylesheets = static fn (Crawler $page): string => implode("\n", $page->filter('link[rel=stylesheet]')->each(static fn (Crawler $link): string => (string) $link->attr('href')));

        self::assertCount(1, $post->filter('.skip-link'), 'The default theme\'s layout.');
        self::assertStringNotContainsString('/quire-theme-default/', $stylesheets($post), 'Without its stylesheet.');
        self::assertSame(1, preg_match_all('#/quire-fixture-default-own-look/own-[^/\n]+\.css$#m', $stylesheets($post)), 'With its own.');
        self::assertSame(1, preg_match_all('#/quire-theme-default/style-[^/\n]+\.css$#m', $stylesheets($defaultPost)), 'The default theme itself keeps its stylesheet.');
    }

    public function testLintWarnsWhenALookOfItsOwnLeavesWhatTheTemplatesPrintUnstyled(): void
    {
        $lint = function (string $theme): string {
            $kernel = $this->kernel($theme);
            $tester = new CommandTester(new Application($kernel)->find('quire:theme:lint'));
            $tester->execute([]);
            $kernel->shutdown();

            return preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
        };

        self::assertStringContainsString('its own stylesheets have no rule for [hidden], .visually-hidden, .skip-link, which the templates it inherits print', $lint('quire-fixture-default-own-look-bare'), 'A rule in a comment or for another class doesn\'t count.');
        self::assertStringNotContainsString('which the templates it inherits print', $lint('quire-fixture-default-own-look'), 'Not when it styles them.');
        self::assertStringNotContainsString('which the templates it inherits print', $lint('quire-fixture-default-child'), 'Nor for a child that keeps its parent\'s stylesheet.');
    }

    public function testLintWarnsWhenALookOfItsOwnLeavesTheInheritedCardUnstyled(): void
    {
        $lint = function (string $theme): string {
            $kernel = $this->kernel($theme);
            $tester = new CommandTester(new Application($kernel)->find('quire:theme:lint'));
            $tester->execute([]);
            $kernel->shutdown();

            return preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
        };

        self::assertStringContainsString('its lists and the admin\'s preview show items with the card it inherits from "quire-theme-default"', $lint('quire-fixture-default-own-look-bare'));
        self::assertStringNotContainsString('with the card it inherits', $lint('quire-fixture-default-own-look'), 'Not when its stylesheet has a rule for the card.');
        self::assertStringNotContainsString('with the card it inherits', $lint('quire-fixture-default-child'), 'Nor for a child that keeps its parent\'s stylesheet.');
    }

    #[DataProvider('provideThemes')]
    public function testTheThemePassesItsChecks(string $theme): void
    {
        $kernel = $this->kernel($theme);
        $tester = new CommandTester(new Application($kernel)->find('quire:theme:lint'));

        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        $kernel->shutdown();
    }

    /**
     * A post page and the homepage, on a site with the theme and the fixture extension (and a page in
     * its navigation, with $withPage).
     *
     * @return array{Crawler, Crawler}
     */
    private function pages(string $theme, bool $withPage = false): array
    {
        $kernel = $this->kernel($theme);
        $client = new KernelBrowser($kernel);
        $client->disableReboot();
        $connection = $this->service($kernel, Connection::class);
        $connection->beginTransaction();

        try {
            $writer = $this->service($kernel, ContentWriter::class);
            $post = $writer->create(new CreateContent('post', 'Hello world', body: 'The body.'));
            $writer->transition($post->id, $post->version, Status::PUBLISH, new \DateTimeImmutable('2026-01-15 10:00:00'));

            if ($withPage) {
                // A top-level page: the site's navigation
                $page = $writer->create(new CreateContent('page', 'About', body: 'Who we are.'));
                $writer->transition($page->id, $page->version, Status::PUBLISH, new \DateTimeImmutable('2026-01-15 10:00:00'));
            }

            $pages = [$client->request('GET', '/blog/hello-world'), $client->request('GET', '/')];
            self::assertSame(200, $client->getResponse()->getStatusCode());

            return $pages;
        } finally {
            $connection->rollBack();
            $kernel->shutdown();
        }
    }

    private function kernel(string $theme): TestKernel
    {
        $kernel = new TestKernel(['quire-fixture-hello'], TestInstallation::projectDir().'/tests/Fixtures/installed.json', theme: $theme);
        $kernel->boot();

        return $kernel;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(TestKernel $kernel, string $class): object
    {
        // @phpstan-ignore symfonyContainer.serviceNotFound (the test container, which TestKernel enables)
        $container = $kernel->getContainer()->get('test.service_container');
        \assert($container instanceof ContainerInterface);
        $service = $container->get($class);
        \assert($service instanceof $class);

        return $service;
    }
}
