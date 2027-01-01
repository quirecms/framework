<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Quire\Admin\Controller\ThemesController;
use Quire\Admin\Preferences\UnderTheHood;
use Quire\Admin\Security\ConfirmGuard;
use Quire\Admin\Site\Refusals;
use Quire\Extension\ExtensionManager;
use Quire\Extension\InstalledExtensions;
use Quire\Extension\Rebuild\AppRebuilderInterface;
use Quire\Extension\Rebuild\RebuildFailedException;
use Quire\Settings\Settings;
use Quire\Settings\SettingsSchema;
use Quire\Testing\AdminTestCase;
use Quire\Testing\TestInstallation;
use Quire\Theme\Navigation\Menu\Menus;
use Quire\Theme\ThemeChecks;
use Quire\Theme\ThemePreview;
use Quire\Theme\Themes;
use Quire\Theme\ThemeSwitcher;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The themes' page on a site whose theme can be changed: why one can't be used, and what the site uses
 * after a change that failed, by name.
 */
final class ThemeRefusalsTest extends AdminTestCase
{
    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testAFailedChangeSaysWhichThemeTheSiteStillUses(): void
    {
        $settings = $this->unpinThemes('quire-fixture-head-tags', null);
        $this->signIn('admin');
        $crawler = $this->client->request('GET', '/admin/themes');
        $this->client->submit($crawler->filter('form[action="/admin/themes"]')->reduce(static fn (Crawler $form): bool => 'quire-fixture-base' === $form->filter('[name=theme]')->attr('value'))->form());
        $this->client->followRedirect();

        self::assertSelectorTextSame('.q-notice--error', 'Fixture Theme Base couldn’t be used, so the site still uses Fixture Theme Head Tags. Ask whoever runs the site to find out why.');
        self::assertSame('quire-fixture-head-tags', $settings->get(Themes::SETTING));
    }

    public function testAThemeThatCantBeUsedSaysWhyWithoutIds(): void
    {
        $this->unpinThemes('quire-fixture-orphan', 'The theme "quire-fixture-orphan" inherits from "quire-fixture-gone".');
        $admin = $this->signIn('admin');
        $main = $this->client->request('GET', '/admin/themes')->filter('main');

        self::assertSame('Fixture Theme Orphan can’t be used, because a theme it builds on is missing or doesn’t work. Whoever runs the site can fix it. The site uses Quire’s built-in templates for now.', $main->filter('.q-notice--error')->first()->text());
        self::assertStringNotContainsString('quire-fixture-gone', $main->text(), 'Nor as what it\'s based on.');

        $this->showDeveloperDetails($admin);
        self::assertStringContainsString('inherits from "quire-fixture-gone"', $this->client->request('GET', '/admin/themes')->filter('.q-notice--error .q-technical')->text());
    }

    /**
     * @param string|null $problem Why the theme that's set couldn't be used when the site was built
     */
    private function unpinThemes(string $selected, ?string $problem): Settings
    {
        $container = self::getContainer();
        $settings = new Settings($this->service(SettingsSchema::class), $this->connection(), $this->service(EventDispatcherInterface::class), new NativeClock());
        $settings->set(Themes::SETTING, $selected);
        $themes = new Themes($this->service(InstalledExtensions::class), $this->service(ExtensionManager::class), $settings, configured: null, chain: [], problem: $problem, pinned: false);
        $rebuilder = new class implements AppRebuilderInterface {
            public function rebuild(bool $migrate, \Closure $output): void
            {
                if ($migrate) {
                    throw new RebuildFailedException('"bin/console cache:clear" failed with exit code 1.');
                }
            }
        };
        $container->set(ThemesController::class, new ThemesController(
            $themes,
            new ThemeSwitcher($themes, $rebuilder),
            $this->service(Security::class),
            $this->service(UrlGeneratorInterface::class),
            $this->service(CsrfTokenManagerInterface::class),
            $this->service(TranslatorInterface::class),
            $this->service(Environment::class),
            $this->service(ThemePreview::class),
            $this->service(ConfirmGuard::class),
            $this->service(ThemeChecks::class),
            $this->service(Menus::class),
            $this->service(Refusals::class),
            $this->service(UnderTheHood::class),
        ));

        return $settings;
    }
}
