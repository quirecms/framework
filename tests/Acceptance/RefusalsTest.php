<?php

declare(strict_types=1);

namespace App\Tests\Acceptance;

use PHPUnit\Framework\Attributes\DataProvider;
use Quire\Admin\Permission\AccessReasons;
use Quire\Admin\Site\Refusals;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Extension\Exception\DependencyException;
use Quire\Extension\Exception\DependencyProblem;
use Quire\Extension\Exception\ExtensionRequiredBySiteException;
use Quire\Extension\ExtensionManager;
use Quire\Extension\InstalledExtensions;
use Quire\Extension\Rebuild\RebuildFailedException;
use Quire\Extension\Rebuild\RebuildOutcome;
use Quire\Permission\AccessCause;
use Quire\Permission\AccessCauseKind;
use Quire\Permission\AccessExplanation;
use Quire\Testing\AdminTestCase;
use Quire\Tests\Extension\FakeComposerInstallation;
use Quire\Tests\Extension\InMemoryExtensionStateStore;
use Quire\Theme\Exception\ThemeException;
use Quire\Theme\Exception\ThemeRefusal;
use Quire\Translation\Labels;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Why something is refused, or became of a change that failed, is said by name and in each language: never
 * with an ID, a class, a command or what's in an exception's message.
 */
final class RefusalsTest extends AdminTestCase
{
    /** In every exception's message here, so a page that prints one is found out */
    private const string RAW = 'RAW "quire-forms" bin/console';

    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-forms', 'quire-media', 'quire-seo', 'quire-search', 'quire-privacy', 'quire-analytics', 'quire-newsletter'];

    /**
     * @param \Closure(Refusals): string $said
     */
    #[DataProvider('refusals')]
    public function testARefusalIsSaidByName(string $english, \Closure $said): void
    {
        $refusals = $this->onASite();
        self::assertSame($english, $said($refusals));
        $this->inOtherLanguages($english, static fn (): string => $said($refusals));
    }

    /**
     * @return iterable<string, array{string, \Closure(Refusals): string}>
     */
    public static function refusals(): iterable
    {
        $extension = static fn (\Throwable $e, string $id, string $action, string ...$plan): \Closure => static fn (Refusals $refusals): string => $refusals->extension($e, $id, $action, array_values($plan));
        $theme = static fn (?string $id, ?ThemeRefusal $refusal, ?string $needs = null): \Closure => static fn (Refusals $refusals): string => $refusals->theme(new ThemeException(self::RAW, refusal: $refusal, theme: $id, needs: $needs), $id);
        $changed = static fn (?string $id, ?string $previous, ?RebuildOutcome $outcome, bool $rebuilt = true): \Closure => static fn (Refusals $refusals): string => $refusals->themeRebuild(new RebuildFailedException(self::RAW, outcome: $outcome, rebuilt: $rebuilt), $id, $previous);

        yield 'needed by another' => ['Privacy and cookies is needed by Analytics. To switch it off, switch off Analytics first.', $extension(new DependencyException(self::RAW, problem: DependencyProblem::Required, extension: 'quire-privacy', other: 'quire-analytics'), 'quire-privacy', 'disable')];
        yield 'needs one that isn’t installed' => ['Newsletter needs another extension that isn’t installed. Whoever runs the site can add it.', $extension(new DependencyException(self::RAW, problem: DependencyProblem::NotInstalled, extension: 'quire-newsletter', other: 'acme-gone'), 'quire-newsletter', 'enable')];
        yield 'needs one that can’t run' => ['Newsletter can’t be switched on, because something it needs doesn’t work. Whoever runs the site can fix it.', $extension(new DependencyException(self::RAW, problem: DependencyProblem::CantRun, extension: 'quire-newsletter'), 'quire-newsletter', 'enable')];
        yield 'a field of a known type' => ['Post uses a field from Media. Remove the field first.', $extension(new DependencyException(self::RAW, problem: DependencyProblem::FieldInUse, extension: 'quire-media', contentType: 'post'), 'quire-media', 'disable')];
        yield 'a field of a type that’s gone' => ['A content type uses a field from Media. Remove the field first.', $extension(new DependencyException(self::RAW, problem: DependencyProblem::FieldInUse, extension: 'quire-media', contentType: 'acme_gone'), 'quire-media', 'disable')];
        yield 'a reason it doesn’t know, on' => ['Media can’t be switched on at the moment. Ask whoever runs the site to find out why.', $extension(new DependencyException(self::RAW), 'quire-media', 'enable')];
        yield 'a reason it doesn’t know, off' => ['Media can’t be switched off at the moment. Ask whoever runs the site to find out why.', $extension(new DependencyException(self::RAW), 'quire-media', 'disable')];
        yield 'needed by another, its data' => ['Privacy and cookies is needed by Analytics. To delete its data, switch off Analytics first.', $extension(new DependencyException(self::RAW, problem: DependencyProblem::Required, extension: 'quire-privacy', other: 'quire-analytics'), 'quire-privacy', 'purge')];
        yield 'needed by the site' => ['Media is needed by the site, so it can’t be switched off here.', $extension(new ExtensionRequiredBySiteException(['quire-media']), 'quire-media', 'disable')];
        yield 'not switched on' => ['Forms couldn’t be switched on, so it’s off again. Ask whoever runs the site to find out why.', $extension(new RebuildFailedException(self::RAW, outcome: RebuildOutcome::PutBack, rebuilt: true), 'quire-forms', 'enable', 'quire-forms')];
        yield 'several not switched on' => ['Forms, Newsletter couldn’t be switched on, so they’re off again. Ask whoever runs the site to find out why.', $extension(new RebuildFailedException(self::RAW, outcome: RebuildOutcome::PutBack, rebuilt: true), 'quire-newsletter', 'enable', 'quire-forms', 'quire-newsletter')];
        yield 'not switched on, nor rebuilt' => ['Forms couldn’t be switched on, and the site couldn’t be rebuilt. Pages may not work until whoever runs the site has fixed it. Tell them now.', $extension(new RebuildFailedException(self::RAW, outcome: RebuildOutcome::PutBack), 'quire-forms', 'enable', 'quire-forms')];
        yield 'off, not rebuilt' => ['Forms is marked as off, but the site couldn’t be rebuilt. Whoever runs the site needs to finish it.', $extension(new RebuildFailedException(self::RAW, outcome: RebuildOutcome::Kept), 'quire-forms', 'disable', 'quire-forms')];
        yield 'deleted, not rebuilt' => ['Forms is marked as off, but the site couldn’t be rebuilt. Whoever runs the site needs to finish it. The data is already deleted.', $extension(new RebuildFailedException(self::RAW, outcome: RebuildOutcome::Kept), 'quire-forms', 'purge', 'quire-forms')];
        yield 'not rebuilt' => ['The site couldn’t be rebuilt. Whoever runs the site needs to fix it.', $extension(new RebuildFailedException(self::RAW), 'quire-forms', 'enable', 'quire-forms')];
        yield 'data of one that’s gone' => ['An extension this site no longer has can’t run at the moment, so its data can’t be deleted. Switch it off without deleting data, or ask whoever runs the site to fix it first.', static fn (Refusals $refusals): string => (string) $refusals->purge(['acme-gone'])];
        yield 'doesn’t run' => ['It can’t run, because something it needs is missing, switched off or doesn’t work.', static fn (Refusals $refusals): string => $refusals->broken()];
        yield 'extensions set elsewhere' => ['Whoever runs the site decides which extensions are on, so it can’t be changed here.', static fn (Refusals $refusals): string => $refusals->extensionsReadOnly()];

        yield 'a theme that’s gone' => ['That theme isn’t installed on this site.', $theme('acme-gone', ThemeRefusal::NotInstalled)];
        yield 'a theme whose parent is gone' => ['Driftwood can’t be used, because a theme it builds on is missing or doesn’t work. Whoever runs the site can fix it.', $theme('quire-fixture-orphan', ThemeRefusal::ParentNotInstalled, 'quire-fixture-gone')];
        yield 'a theme in a circle' => ['Driftwood can’t be used, because a theme it builds on is missing or doesn’t work. Whoever runs the site can fix it.', $theme('quire-fixture-orphan', ThemeRefusal::Circle)];
        yield 'a theme whose extension is gone' => ['Harbor needs an extension that isn’t installed. Whoever runs the site can add it.', $theme('quire-fixture-base', ThemeRefusal::ExtensionNotRunning, 'acme-gone')];
        yield 'a theme whose extension is on, and broken' => ['Harbor needs the extension Media, which doesn’t work at the moment. Whoever runs the site can fix it.', $theme('quire-fixture-base', ThemeRefusal::ExtensionNotRunning, 'quire-media')];
        yield 'a theme set elsewhere' => ['Whoever runs the site decides which theme is used, so it can’t be changed here.', $theme('quire-fixture-base', ThemeRefusal::ReadOnly)];
        yield 'a theme, a reason it doesn’t know' => ['Harbor can’t be used at the moment. Ask whoever runs the site to find out why.', $theme('quire-fixture-base', null)];
        yield 'the chosen theme is gone' => ['The theme that was chosen couldn’t be used, so the site uses Quire’s built-in templates for now. Choose a theme below, or ask whoever runs the site for help.', static fn (Refusals $refusals): string => $refusals->selectedTheme(new ThemeException(self::RAW, refusal: ThemeRefusal::NotInstalled), 'acme-gone')];
        yield 'the chosen theme’s parent is gone' => ['Driftwood can’t be used, because a theme it builds on is missing or doesn’t work. Whoever runs the site can fix it. The site uses Quire’s built-in templates for now.', static fn (Refusals $refusals): string => $refusals->selectedTheme(new ThemeException(self::RAW, refusal: ThemeRefusal::ParentNotInstalled), 'quire-fixture-orphan')];

        yield 'the old theme is back' => ['Lighthouse couldn’t be used, so the site still uses Harbor. Ask whoever runs the site to find out why.', $changed('quire-fixture-child', 'quire-fixture-base', RebuildOutcome::PutBack)];
        yield 'the built-in templates are back' => ['Lighthouse couldn’t be used, so the site still uses Quire\'s built-in templates. Ask whoever runs the site to find out why.', $changed('quire-fixture-child', null, RebuildOutcome::PutBack)];
        yield 'the old theme is back after the built-in templates' => ['Quire\'s built-in templates couldn’t be used, so the site still uses Harbor. Ask whoever runs the site to find out why.', $changed(null, 'quire-fixture-base', RebuildOutcome::PutBack)];
        yield 'neither theme' => ['Lighthouse couldn’t be used, and neither could Harbor. The site uses Quire’s built-in templates for now. Choose another theme, or ask whoever runs the site for help.', $changed('quire-fixture-child', 'quire-fixture-base', RebuildOutcome::BuiltIn)];
        yield 'nor the one before, which is gone' => ['Lighthouse couldn’t be used, and neither could the previous theme. The site uses Quire’s built-in templates for now. Choose another theme, or ask whoever runs the site for help.', $changed('quire-fixture-child', 'acme-gone', RebuildOutcome::BuiltIn)];
        yield 'the theme, not rebuilt' => ['Lighthouse couldn’t be used, and the site couldn’t be rebuilt with Harbor. Pages may not work until whoever runs the site has fixed it. Tell them now.', $changed('quire-fixture-child', 'quire-fixture-base', RebuildOutcome::PutBack, false)];
        yield 'neither theme, not rebuilt' => ['Lighthouse couldn’t be used, and the site couldn’t be rebuilt with Quire\'s built-in templates. Pages may not work until whoever runs the site has fixed it. Tell them now.', $changed('quire-fixture-child', 'quire-fixture-base', RebuildOutcome::BuiltIn, false)];
        yield 'a theme, not rebuilt, no outcome' => ['The site couldn’t be rebuilt. Whoever runs the site needs to fix it.', $changed('quire-fixture-child', 'quire-fixture-base', null, false)];
    }

    #[DataProvider('causes')]
    public function testWhySomeoneMayIsSaidByName(string $english, AccessCause $cause): void
    {
        $reasons = $this->service(AccessReasons::class);
        $said = static fn (): string => $reasons->of(new AccessExplanation(false, [self::RAW], causes: [$cause]), 'content.post.publish')[0]['text'];
        self::assertSame($english, $said());
        $this->inOtherLanguages($english, $said);
    }

    /**
     * @return iterable<string, array{string, AccessCause}>
     */
    public static function causes(): iterable
    {
        yield 'unknown' => ['This permission doesn’t exist on this site.', new AccessCause(AccessCauseKind::UnknownAbility)];
        yield 'suspended' => ['They’re suspended, so they can’t sign in. Like any visitor, they can still do what everyone may.', new AccessCause(AccessCauseKind::Suspended)];
        yield 'admin' => ['As Admin, they can do everything except use protected permissions.', new AccessCause(AccessCauseKind::Admin, ['admin'])];
        yield 'role' => ['Their role Editor gives it.', new AccessCause(AccessCauseKind::Role, ['editor'])];
        yield 'role, added' => ['Their role Editor gives it. It was added to that role on this site.', new AccessCause(AccessCauseKind::RoleAdded, ['editor'])];
        yield 'personal' => ['It was given to them personally.', new AccessCause(AccessCauseKind::Personal, ['quire-personal_data-manage'])];
        yield 'everyone' => ['Everyone has it, also without signing in.', new AccessCause(AccessCauseKind::Everyone)];
        yield 'everyone, added' => ['Everyone has it, also without signing in. This was added on this site.', new AccessCause(AccessCauseKind::EveryoneAdded)];
        yield 'an extension gives it' => ['The extension Media gives it to them.', new AccessCause(AccessCauseKind::RuleGrants, owner: 'quire-media', rule: self::class)];
        yield 'an extension refuses' => ['The extension Privacy and cookies doesn’t allow it, whatever their roles say.', new AccessCause(AccessCauseKind::RuleRefuses, owner: 'quire-privacy', rule: self::class)];
        yield 'a theme gives it' => ['The theme Default gives it to them.', new AccessCause(AccessCauseKind::RuleGrants, owner: 'quire-theme-default', rule: self::class)];
        yield 'a theme refuses' => ['The theme Default doesn’t allow it, whatever their roles say.', new AccessCause(AccessCauseKind::RuleRefuses, owner: 'quire-theme-default', rule: self::class)];
        yield 'the site gives it' => ['A rule of this site gives it to them.', new AccessCause(AccessCauseKind::RuleGrants, owner: 'site', rule: self::class)];
        yield 'the site refuses' => ['A rule of this site doesn’t allow it, whatever their roles say.', new AccessCause(AccessCauseKind::RuleRefuses, owner: 'site', rule: self::class)];
        yield 'kept up to date' => ['Nobody can do this by hand: an extension keeps these items up to date.', new AccessCause(AccessCauseKind::RuleRefuses, owner: 'core', rule: self::class)];
        yield 'one role' => ['Their role Editor doesn’t give it.', new AccessCause(AccessCauseKind::NoneOfTheirRoles, ['editor'])];
        yield 'several roles, one of the host application’s' => ['None of their roles (Editor, Member) gives it.', new AccessCause(AccessCauseKind::NoneOfTheirRoles, ['editor', 'member', 'ROLE_HOST'])];
        yield 'only roles of the host application' => ['They have no roles, and it isn’t something everyone may do.', new AccessCause(AccessCauseKind::NoneOfTheirRoles, ['ROLE_HOST'])];
        yield 'no roles' => ['They have no roles, and it isn’t something everyone may do.', new AccessCause(AccessCauseKind::NoRoles)];
        yield 'protected' => ['It\'s a protected permission: even admins need it given to them.', new AccessCause(AccessCauseKind::Protected)];
        yield 'taken from a role' => ['Their role Editor no longer gives it: it was taken away on this site.', new AccessCause(AccessCauseKind::TakenFromRoles, ['editor'])];
        yield 'taken from roles' => ['Their roles Editor, Member no longer give it: it was taken away on this site.', new AccessCause(AccessCauseKind::TakenFromRoles, ['editor', 'member'])];
        yield 'taken from roles that are gone' => ['They have no roles, and it isn’t something everyone may do.', new AccessCause(AccessCauseKind::TakenFromRoles, ['gone'])];
        yield 'taken from everyone' => ['It was taken away from everyone on this site.', new AccessCause(AccessCauseKind::TakenFromEveryone)];
        yield 'own' => ['Only for items they wrote.', new AccessCause(AccessCauseKind::OwnOnly)];
        yield 'per item' => ['For a particular item, an extension may decide differently.', new AccessCause(AccessCauseKind::PerItem)];
    }

    public function testSwitchingAnExtensionOffSaysWhatStopsWorking(): void
    {
        $installed = $this->service(InstalledExtensions::class);
        self::getContainer()->set(ExtensionManager::class, new ExtensionManager($installed, new InMemoryExtensionStateStore(['quire-admin', 'quire-media']), new EventDispatcher()));
        $this->signIn('admin');

        self::assertStringContainsString('admin page', $this->client->request('GET', '/admin/extensions/quire-media/disable')->filter('main p:contains("This stops working")')->text());
    }

    public function testOnlyWhatOneMayDoWithContentIsAboutAnItem(): void
    {
        $this->signIn('admin');
        $this->createUser('Kim Ono', ['editor']);
        $item = 'For a particular item, an extension may decide differently.';

        self::assertStringContainsString($item, $this->client->request('GET', '/admin/access?user=kim-ono&ability=content.post.publish')->filter('.access-result')->text());
        self::assertStringNotContainsString($item, $this->client->request('GET', '/admin/access?user=kim-ono&ability=quire.settings.manage')->filter('.access-result')->text());
    }

    public function testCheckAccessShowsARuleOnlyAsADeveloperDetail(): void
    {
        $admin = $this->signIn('admin');
        $this->createUser('Kim Ono', ['editor']);
        $url = '/admin/access?user=kim-ono&ability=content.post.publish';
        $card = $this->client->request('GET', $url)->filter('.access-result');

        self::assertStringContainsString('Their role Editor gives it.', $card->text());
        self::assertDoesNotMatchRegularExpression('/quire-|\\\\|content\.post/', $card->text());

        // The media library's rule lets whoever writes posts use it
        $url = '/admin/access?user=kim-ono&ability=quire-media.library.browse';
        $card = $this->client->request('GET', $url)->filter('.access-result');
        self::assertStringContainsString('The extension Media gives it to them.', $card->text());
        self::assertCount(0, $card->filter('.q-technical'));

        $this->showDeveloperDetails($admin);
        self::assertStringContainsString('BrowseRule', $this->client->request('GET', $url)->filter('.access-result .q-technical')->text());
    }

    /**
     * On a site whose extensions can be switched, with a few extensions and themes.
     */
    private function onASite(): Refusals
    {
        $composer = new FakeComposerInstallation();

        foreach (['forms' => 'Forms', 'media' => 'Media', 'privacy' => 'Privacy and cookies', 'analytics' => 'Analytics', 'newsletter' => 'Newsletter'] as $name => $title) {
            $composer->addPackage('quire/'.$name, overrides: ['extra' => ['quire' => ['title' => $title, 'requires' => 'analytics' === $name ? ['quire-privacy'] : []]]]);
        }

        foreach (['base' => 'Harbor', 'child' => 'Lighthouse', 'orphan' => 'Driftwood'] as $name => $title) {
            $composer->addPackage('quire/fixture-'.$name, 'quire-theme', ['extra' => ['quire' => ['title' => $title]]]);
        }

        $installed = new InstalledExtensions($composer->installedJsonPath());
        $installed->extensionsAndThemes();

        return new Refusals($installed, new ExtensionManager($installed, new InMemoryExtensionStateStore(['quire-media', 'quire-privacy', 'quire-analytics']), new EventDispatcher()), $this->service(ContentTypeRegistry::class), $this->service(Labels::class), $this->service(TranslatorInterface::class));
    }

    /**
     * @param \Closure(): string $said
     */
    private function inOtherLanguages(string $english, \Closure $said): void
    {
        self::assertDoesNotMatchRegularExpression('/RAW|acme|quire-|bin\/|\\\\|[{}]|ROLE_/', $english);
        $translator = $this->service(TranslatorInterface::class);
        \assert($translator instanceof LocaleAwareInterface);

        foreach (['de', 'mk'] as $locale) {
            $translator->setLocale($locale);
            $text = $said();
            self::assertNotSame($english, $text, $locale);
            self::assertDoesNotMatchRegularExpression('/RAW|acme|quire-|bin\/|\\\\|[{}]|ROLE_|\b(the|can’t|whoever)\b/i', $text, $locale);
        }

        $translator->setLocale('en');
    }
}
