<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\RecordingAppRebuilder;
use Doctrine\DBAL\Connection;
use Quire\Extension\ExtensionManager;
use Quire\Extension\InstalledExtensions;
use Quire\Extension\Rebuild\RebuildFailedException;
use Quire\Extension\Rebuild\RebuildOutcome;
use Quire\Settings\Exception\InvalidSettingValueException;
use Quire\Settings\Settings;
use Quire\Settings\SettingsSchema;
use Quire\Theme\Console\UseThemeCommand;
use Quire\Theme\Exception\ThemeException;
use Quire\Theme\Exception\ThemeRefusal;
use Quire\Theme\Internal\ActiveThemeValidator;
use Quire\Theme\Themes;
use Quire\Theme\ThemeSwitcher;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Changing the theme at runtime, as on a site whose extensions aren't pinned. (The test environment pins
 * them, so the services are set up here the way they are then.).
 */
final class UseThemeTest extends KernelTestCase
{
    private Connection $connection;

    private Settings $settings;

    private RecordingAppRebuilder $rebuilder;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $this->connection = $container->get(Connection::class);
        $this->connection->beginTransaction();
        $installed = $container->get(InstalledExtensions::class);
        $extensions = $container->get(ExtensionManager::class);
        $this->settings = new Settings($container->get(SettingsSchema::class), $this->connection, $container->get(EventDispatcherInterface::class), new NativeClock(), validators: [new ActiveThemeValidator($installed, $extensions, pinned: false)]);
        $this->rebuilder = new RecordingAppRebuilder();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testUsingAThemeStoresItAndRebuildsTheApplication(): void
    {
        [$status, $output] = $this->use('quire-fixture-child');

        self::assertSame(0, $status, $output);
        self::assertStringContainsString('The site uses "quire-fixture-child".', $output);
        self::assertSame('quire-fixture-child', $this->settings->get(Themes::SETTING));
        self::assertSame([true], $this->rebuilder->calls);

        [$status] = $this->use(null);

        self::assertSame(0, $status);
        self::assertNull($this->settings->get(Themes::SETTING));
    }

    public function testThemesThatCantBeUsedAreRefused(): void
    {
        [$status, $output] = $this->use('quire-fixture-orphan');

        self::assertSame(1, $status);
        self::assertStringContainsString('inherits from "quire-fixture-gone", which isn\'t installed', $output);
        self::assertSame(Themes::DEFAULT, $this->settings->get(Themes::SETTING), 'Unchanged.');
        self::assertSame([], $this->rebuilder->calls);

        $this->expectException(InvalidSettingValueException::class);
        $this->expectExceptionMessageIsOrContains('No theme with ID "acme-missing" is installed. Installed: "quire-fixture-base", ');
        $this->settings->set(Themes::SETTING, 'acme-missing');
    }

    public function testAFailedRebuildPutsThePreviousThemeBack(): void
    {
        $this->rebuilder = new RecordingAppRebuilder(failWith: 'The theme\'s extend.php failed.');

        [$status, $output] = $this->use('quire-fixture-base');

        self::assertSame(1, $status);
        self::assertStringContainsString('The theme\'s extend.php failed. The previous theme is back in use.', $output);
        self::assertSame(Themes::DEFAULT, $this->settings->get(Themes::SETTING));
        self::assertSame([true, false], $this->rebuilder->calls);
    }

    public function testAFailedChangeSaysWhatTheSiteUsesNow(): void
    {
        $this->settings->set(Themes::SETTING, 'quire-fixture-base');
        $this->rebuilder = new RecordingAppRebuilder(failWith: 'It failed.');
        $failed = $this->failureOf('quire-fixture-child');

        self::assertSame([RebuildOutcome::PutBack, true], [$failed->outcome, $failed->rebuilt]);
        self::assertSame('quire-fixture-base', $this->settings->get(Themes::SETTING));

        $this->rebuilder = new RecordingAppRebuilder(failWith: 'It failed.', failAll: true);
        $failed = $this->failureOf('quire-fixture-child');

        self::assertSame([RebuildOutcome::PutBack, false], [$failed->outcome, $failed->rebuilt]);
        self::assertSame('It failed. The previous theme is back in use. But rebuilding the application for that failed too: It failed.', $failed->getMessage());
        self::assertSame('quire-fixture-base', $this->settings->get(Themes::SETTING));
    }

    public function testThePreviousThemeThatCantBeUsedAnyMoreIsntPutBack(): void
    {
        // Set while it was installed
        $container = self::getContainer();
        new Settings($container->get(SettingsSchema::class), $this->connection, $container->get(EventDispatcherInterface::class), new NativeClock())->set(Themes::SETTING, 'quire-fixture-gone');
        $this->settings->reset();
        $this->rebuilder = new RecordingAppRebuilder(failWith: 'It failed.');
        $failed = $this->failureOf('quire-fixture-base');

        self::assertSame([RebuildOutcome::BuiltIn, true], [$failed->outcome, $failed->rebuilt]);
        self::assertSame('It failed. The previous theme can\'t be used either, so the site uses Quire\'s built-in templates.', $failed->getMessage());
        self::assertNull($this->settings->get(Themes::SETTING));
    }

    public function testARefusalSaysWhichThemeNeedsWhat(): void
    {
        try {
            $this->switcher()->use('quire-fixture-orphan', static function (): void {});
            self::fail('It was accepted.');
        } catch (ThemeException $e) {
            self::assertSame([ThemeRefusal::ParentNotInstalled, 'quire-fixture-orphan', 'quire-fixture-gone'], [$e->refusal, $e->theme, $e->needs]);
        }
    }

    private function failureOf(?string $id): RebuildFailedException
    {
        try {
            $this->switcher()->use($id, static function (): void {});
        } catch (RebuildFailedException $e) {
            return $e;
        }

        self::fail('The failure was ignored.');
    }

    private function switcher(): ThemeSwitcher
    {
        $container = self::getContainer();

        return new ThemeSwitcher(new Themes($container->get(InstalledExtensions::class), $container->get(ExtensionManager::class), $this->settings, configured: null, chain: [], problem: null, pinned: false), $this->rebuilder);
    }

    /**
     * @return array{int, string}
     */
    private function use(?string $id): array
    {
        $output = new BufferedOutput();
        $status = new UseThemeCommand($this->switcher())(new SymfonyStyle(new ArrayInput([]), $output), $id, none: null === $id);

        return [$status, (string) preg_replace('/\s+/', ' ', $output->fetch())];
    }
}
