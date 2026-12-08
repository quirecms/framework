<?php

declare(strict_types=1);

namespace Quire\Tests\Extension\Console;

use PHPUnit\Framework\TestCase;
use Quire\Extension\Console\DisableExtensionCommand;
use Quire\Extension\Console\EnableExtensionCommand;
use Quire\Extension\ExtensionManager;
use Quire\Extension\ExtensionSwitcher;
use Quire\Extension\InstalledExtensions;
use Quire\Extension\State\ExtensionStateStoreInterface;
use Quire\Extension\State\PinnedExtensionStateStore;
use Quire\Extension\State\SiteRequiredStateStore;
use Quire\Tests\Extension\FakeAppRebuilder;
use Quire\Tests\Extension\FakeComposerInstallation;
use Quire\Tests\Extension\FakeExtensionPurger;
use Quire\Tests\Extension\InMemoryExtensionStateStore;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class EnableDisableExtensionCommandTest extends TestCase
{
    private FakeComposerInstallation $composer;

    private FakeAppRebuilder $rebuilder;

    private FakeExtensionPurger $purger;

    protected function setUp(): void
    {
        $this->rebuilder = new FakeAppRebuilder();
        $this->purger = new FakeExtensionPurger();
        $this->composer = new FakeComposerInstallation()
            ->addPackage('quire/reviews', overrides: ['extra' => ['quire' => ['requires' => ['quire-comments']]]])
            ->addPackage('quire/comments')
            ->addPackage('quire/seo');
    }

    public function testEnable(): void
    {
        $state = new InMemoryExtensionStateStore();
        $tester = $this->enable($state);

        self::assertSame(Command::SUCCESS, $tester->execute(['ids' => ['quire-seo']]));
        self::assertStringContainsString('Enabled: quire-seo.', $tester->getDisplay());
        self::assertSame(['quire-seo'], $state->enabledIds());
    }

    public function testEnableAsksBeforeEnablingRequirements(): void
    {
        $state = new InMemoryExtensionStateStore();
        $tester = $this->enable($state);
        $tester->setInputs(['yes']);

        self::assertSame(Command::SUCCESS, $tester->execute(['ids' => ['quire-reviews']], ['interactive' => true]));
        self::assertStringContainsString('Required extensions will be enabled too: quire-comments.', $tester->getDisplay());
        self::assertStringContainsString('Enabled: quire-comments, quire-reviews.', $tester->getDisplay());
        self::assertSame(['quire-comments', 'quire-reviews'], $state->enabledIds());
    }

    public function testDecliningTheConfirmationChangesNothing(): void
    {
        $state = new InMemoryExtensionStateStore();
        $tester = $this->enable($state);
        $tester->setInputs(['no']);

        self::assertSame(Command::SUCCESS, $tester->execute(['ids' => ['quire-reviews']], ['interactive' => true]));
        self::assertStringContainsString('Nothing was changed.', $tester->getDisplay());
        self::assertSame([], $state->enabledIds());
    }

    public function testEnableDryRun(): void
    {
        $state = new InMemoryExtensionStateStore();
        $tester = $this->enable($state);

        self::assertSame(Command::SUCCESS, $tester->execute(['ids' => ['quire-reviews'], '--dry-run' => true]));
        self::assertMatchesRegularExpression('/Would enable, in this order:\s+\* quire-comments\s+\* quire-reviews/', $tester->getDisplay());
        self::assertSame([], $state->enabledIds());
    }

    public function testEnableAlreadyEnabled(): void
    {
        $tester = $this->enable(new InMemoryExtensionStateStore(['quire-seo']));

        self::assertSame(Command::SUCCESS, $tester->execute(['ids' => ['quire-seo']]));
        self::assertStringContainsString('Already enabled: quire-seo.', $tester->getDisplay());
    }

    public function testEnableUnknownExtensionFailsWithSuggestion(): void
    {
        $tester = $this->enable(new InMemoryExtensionStateStore());

        self::assertSame(Command::FAILURE, $tester->execute(['ids' => ['quire-sseo']]));
        self::assertStringContainsString('Did you mean "quire-seo"?', preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');
    }

    public function testDisable(): void
    {
        $state = new InMemoryExtensionStateStore(['quire-seo']);
        $tester = $this->disable($state);

        self::assertSame(Command::SUCCESS, $tester->execute(['ids' => ['quire-seo']]));
        self::assertStringContainsString('Disabled: quire-seo.', $tester->getDisplay());
        self::assertSame([], $state->enabledIds());
    }

    public function testDisableBlockedByDependent(): void
    {
        $state = new InMemoryExtensionStateStore(['quire-comments', 'quire-reviews']);
        $tester = $this->disable($state);

        self::assertSame(Command::FAILURE, $tester->execute(['ids' => ['quire-comments']]));
        self::assertStringContainsString('"quire-comments" can\'t be disabled because "quire-reviews" requires it.', preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');
        self::assertSame(['quire-comments', 'quire-reviews'], $state->enabledIds());
    }

    public function testDisableDryRun(): void
    {
        $state = new InMemoryExtensionStateStore(['quire-seo']);
        $tester = $this->disable($state);

        self::assertSame(Command::SUCCESS, $tester->execute(['ids' => ['quire-seo'], '--dry-run' => true]));
        self::assertMatchesRegularExpression('/Would disable:\s+\* quire-seo/', $tester->getDisplay());
        self::assertSame(['quire-seo'], $state->enabledIds());
    }

    public function testDisableAlreadyDisabled(): void
    {
        $tester = $this->disable(new InMemoryExtensionStateStore());

        self::assertSame(Command::SUCCESS, $tester->execute(['ids' => ['quire-seo']]));
        self::assertStringContainsString('Already disabled: quire-seo.', $tester->getDisplay());
    }

    public function testPinnedExtensionsCannotBeChanged(): void
    {
        $pinned = new PinnedExtensionStateStore(['quire-seo']);

        $enable = $this->enable($pinned);
        self::assertSame(Command::FAILURE, $enable->execute(['ids' => ['quire-comments']]));
        self::assertStringContainsString('Extensions are pinned in configuration', $enable->getDisplay());

        $disable = $this->disable($pinned);
        self::assertSame(Command::FAILURE, $disable->execute(['ids' => ['quire-seo']]));
        self::assertStringContainsString('Extensions are pinned in configuration', $disable->getDisplay());
    }

    public function testEnableRebuildsAndMigrates(): void
    {
        $this->enable(new InMemoryExtensionStateStore())->execute(['ids' => ['quire-seo']]);

        self::assertSame(['migrate'], $this->rebuilder->calls);
    }

    public function testFailedRebuildDisablesTheExtensionsAgain(): void
    {
        $state = new InMemoryExtensionStateStore();
        $this->rebuilder->failNext = true;
        $tester = $this->enable($state);

        self::assertSame(Command::FAILURE, $tester->execute(['ids' => ['quire-reviews']]));
        self::assertSame([], $state->enabledIds());
        self::assertSame(['migrate', 'no-migrate'], $this->rebuilder->calls);
        self::assertStringContainsString('The extensions were disabled again: quire-comments, quire-reviews.', preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');
    }

    public function testDisableRebuildsWithoutMigrating(): void
    {
        $this->disable(new InMemoryExtensionStateStore(['quire-seo']))->execute(['ids' => ['quire-seo']]);

        self::assertSame(['no-migrate'], $this->rebuilder->calls);
        self::assertSame([], $this->purger->purged);
    }

    public function testPurgeWithForcePurgesDependentsFirst(): void
    {
        $state = new InMemoryExtensionStateStore(['quire-comments', 'quire-reviews', 'quire-seo']);
        $tester = $this->disable($state);

        self::assertSame(Command::SUCCESS, $tester->execute(['ids' => ['quire-comments', 'quire-reviews'], '--purge' => true, '--force' => true]));
        self::assertSame(['quire-reviews', 'quire-comments'], $this->purger->purged);
        self::assertSame(['quire-seo'], $state->enabledIds());
        self::assertStringContainsString('Disabled and purged: quire-comments, quire-reviews.', $tester->getDisplay());
    }

    public function testPurgeRequiresForceWithoutATerminal(): void
    {
        $state = new InMemoryExtensionStateStore(['quire-seo']);
        $tester = $this->disable($state);

        self::assertSame(Command::FAILURE, $tester->execute(['ids' => ['quire-seo'], '--purge' => true], ['interactive' => false]));
        self::assertStringContainsString('Pass --force to purge without confirmation.', $tester->getDisplay());
        self::assertSame([], $this->purger->purged);
        self::assertSame(['quire-seo'], $state->enabledIds());
    }

    public function testDecliningThePurgeChangesNothing(): void
    {
        $state = new InMemoryExtensionStateStore(['quire-seo']);
        $tester = $this->disable($state);
        $tester->setInputs(['no']);

        self::assertSame(Command::FAILURE, $tester->execute(['ids' => ['quire-seo'], '--purge' => true], ['interactive' => true]));
        self::assertSame([], $this->purger->purged);
        self::assertSame(['quire-seo'], $state->enabledIds());
    }

    public function testOnlyRunningExtensionsCanBePurged(): void
    {
        // quire-reviews is enabled but broken: it requires quire-comments, which isn't enabled.
        $tester = $this->disable(new InMemoryExtensionStateStore(['quire-reviews']));

        self::assertSame(Command::FAILURE, $tester->execute(['ids' => ['quire-reviews'], '--purge' => true, '--force' => true]));
        self::assertStringContainsString('Only running extensions can be purged', $tester->getDisplay());
        self::assertSame([], $this->purger->purged);
    }

    public function testDisableRefusesAnExtensionTheSiteRequires(): void
    {
        $state = new SiteRequiredStateStore(new InMemoryExtensionStateStore(['quire-seo']), ['quire-comments']);
        $tester = $this->disable($state, ['quire-comments']);

        foreach ([[], ['--dry-run' => true], ['--purge' => true, '--force' => true]] as $options) {
            self::assertSame(4, $tester->execute(['ids' => ['quire-seo', 'quire-comments'], ...$options]), 'The exit code is a contract with servers.');
            self::assertStringContainsString('The site requires "quire-comments"', $tester->getDisplay());
            self::assertSame(['quire-comments', 'quire-seo'], $state->enabledIds(), 'Nothing is disabled, not even the one that could be.');
        }

        self::assertSame([], $this->purger->purged);
    }

    public function testDisableRefusesWhatARequiredExtensionNeeds(): void
    {
        // quire-reviews requires quire-comments: disabling that would take the required one with it.
        $state = new SiteRequiredStateStore(new InMemoryExtensionStateStore([]), ['quire-comments', 'quire-reviews']);
        $tester = $this->disable($state, ['quire-comments', 'quire-reviews']);

        self::assertSame(DisableExtensionCommand::REQUIRED_BY_SITE, $tester->execute(['ids' => ['quire-comments']]));
        self::assertSame(['quire-comments', 'quire-reviews'], $state->enabledIds());
    }

    public function testTheStoreRefusesWhenTheManagerDoesntKnow(): void
    {
        // A manager built without the requirements still can't disable one: the store refuses it.
        $state = new SiteRequiredStateStore(new InMemoryExtensionStateStore([]), ['quire-comments']);
        $tester = $this->disable($state);

        self::assertSame(DisableExtensionCommand::REQUIRED_BY_SITE, $tester->execute(['ids' => ['quire-comments']]));
        self::assertSame(['quire-comments'], $state->enabledIds());
    }

    public function testDisableStillWorksForWhatTheSiteDoesntRequire(): void
    {
        $state = new SiteRequiredStateStore(new InMemoryExtensionStateStore(['quire-seo']), ['quire-comments']);

        self::assertSame(Command::SUCCESS, $this->disable($state, ['quire-comments'])->execute(['ids' => ['quire-seo']]));
        self::assertSame(['quire-comments'], $state->enabledIds());
    }

    private function enable(ExtensionStateStoreInterface $state): CommandTester
    {
        return new CommandTester(new Command(null, new EnableExtensionCommand($manager = $this->manager($state), new ExtensionSwitcher($manager, $this->purger, $this->rebuilder))));
    }

    /**
     * @param list<string> $requiredBySite
     */
    private function disable(ExtensionStateStoreInterface $state, array $requiredBySite = []): CommandTester
    {
        return new CommandTester(new Command(null, new DisableExtensionCommand($manager = $this->manager($state, $requiredBySite), new ExtensionSwitcher($manager, $this->purger, $this->rebuilder))));
    }

    /**
     * @param list<string> $requiredBySite
     */
    private function manager(ExtensionStateStoreInterface $state, array $requiredBySite = []): ExtensionManager
    {
        return new ExtensionManager(new InstalledExtensions($this->composer->installedJsonPath()), $state, new EventDispatcher(), requiredBySite: $requiredBySite);
    }
}
