<?php

declare(strict_types=1);

namespace Quire\Admin\Site;

use Quire\Content\Type\ContentTypeRegistry;
use Quire\Extension\Exception\DependencyException;
use Quire\Extension\Exception\DependencyProblem;
use Quire\Extension\Exception\ExtensionRequiredBySiteException;
use Quire\Extension\ExtensionManager;
use Quire\Extension\ExtensionManifest;
use Quire\Extension\InstalledExtensions;
use Quire\Extension\Rebuild\RebuildFailedException;
use Quire\Extension\Rebuild\RebuildOutcome;
use Quire\Theme\Exception\ThemeException;
use Quire\Theme\Exception\ThemeRefusal;
use Quire\Theme\Themes;
use Quire\Translation\Labels;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Why an extension or theme can't be changed, or what became of a change that failed, in the page's
 * language and with names. The exceptions' own messages are for whoever runs the site: a page shows them
 * only with "Developer details".
 *
 * @internal
 */
final readonly class Refusals
{
    public function __construct(
        private InstalledExtensions $installed,
        private ExtensionManager $extensions,
        private ContentTypeRegistry $types,
        private Labels $labels,
        private TranslatorInterface $translator,
    ) {
    }

    public function extensionsReadOnly(): string
    {
        return $this->say('Whoever runs the site decides which extensions are on, so it can’t be changed here.');
    }

    public function themeReadOnly(): string
    {
        return $this->say('Whoever runs the site decides which theme is used, so it can’t be changed here.');
    }

    /**
     * @param string       $id     The extension someone wanted to switch on or off
     * @param string       $action "enable", "disable" or "purge"
     * @param list<string> $plan   Every extension the action changes, as far as it's known
     */
    public function extension(\Throwable $e, string $id, string $action, array $plan = []): string
    {
        $title = $this->titleOf($id) ?? $this->say('This extension');
        $names = $this->names([] === $plan ? [$id] : $plan);

        return match (true) {
            $e instanceof RebuildFailedException => $this->extensionRebuild($e, $names, $action),
            null !== $this->extensions->readOnlyReason() => $this->extensionsReadOnly(),
            $e instanceof ExtensionRequiredBySiteException => $this->say('{title} is needed by the site, so it can’t be switched off here.', ['title' => implode(', ', $this->names($e->ids))]),
            $e instanceof AdminStaysOnException => $this->say('{title} is needed by the site, so it can’t be switched off here.', ['title' => $title]),
            $e instanceof DependencyException => $this->dependency($e, $title, $action),
            'purge' === $action && [] !== $plan => $this->purge($plan) ?? $this->general($title, $action),
            default => $this->general($title, $action),
        };
    }

    /**
     * Why these extensions' data can't be deleted, or null when it can: only what runs can delete its data.
     *
     * @param list<string> $plan
     */
    public function purge(array $plan): ?string
    {
        $resolved = $this->extensions->resolve();
        $stopped = $this->names(array_values(array_filter($plan, static fn (string $id): bool => !$resolved->isRunning($id))));

        return [] === $stopped ? null : $this->say('{names} can’t run at the moment, so {count, plural, one {its} other {their}} data can’t be deleted. Switch {count, plural, one {it} other {them}} off without deleting data, or ask whoever runs the site to fix {count, plural, one {it} other {them}} first.', ['names' => implode(', ', $stopped), 'count' => \count($stopped)]);
    }

    /**
     * The extensions that are switched on and need it, so that it can't be switched off before them.
     *
     * @return list<string> Their titles
     */
    public function neededBy(string $id): array
    {
        $resolved = $this->extensions->resolve();
        $needing = array_filter($this->installed->all(), static fn (ExtensionManifest $manifest): bool => \in_array($id, $manifest->requires, true) && ($resolved->isRunning($manifest->id) || isset($resolved->broken[$manifest->id])));

        return array_values(array_map(static fn (ExtensionManifest $manifest): string => $manifest->title, $needing));
    }

    /**
     * Why an extension that's switched on doesn't run.
     */
    public function broken(): string
    {
        return $this->say('It can’t run, because something it needs is missing, switched off or doesn’t work.');
    }

    /**
     * Why a theme can't be used.
     *
     * @param string|null $id The theme it's about; null for Quire's built-in templates
     */
    public function theme(ThemeException $e, ?string $id): string
    {
        $theme = $this->titleOf($id);

        if (ThemeRefusal::ReadOnly === $e->refusal) {
            return $this->themeReadOnly();
        }

        if (null === $theme || ThemeRefusal::NotInstalled === $e->refusal) {
            return $this->say('That theme isn’t installed on this site.');
        }

        if (ThemeRefusal::ExtensionNotRunning === $e->refusal && null !== $e->needs) {
            $needed = $this->titleOf($e->needs);

            return match (true) {
                null === $needed => $this->say('{theme} needs an extension that isn’t installed. Whoever runs the site can add it.', ['theme' => $theme]),
                // On already, so switching it on can't be the advice
                $this->extensions->isEnabled($e->needs) => $this->say('{theme} needs the extension {name}, which doesn’t work at the moment. Whoever runs the site can fix it.', ['theme' => $theme, 'name' => $needed]),
                default => $this->say('{theme} needs the extension {name}. Switch it on first.', ['theme' => $theme, 'name' => $needed]),
            };
        }

        return \in_array($e->refusal, [ThemeRefusal::ParentNotInstalled, ThemeRefusal::Circle], true)
            ? $this->say('{theme} can’t be used, because a theme it builds on is missing or doesn’t work. Whoever runs the site can fix it.', ['theme' => $theme])
            : $this->say('{theme} can’t be used at the moment. Ask whoever runs the site to find out why.', ['theme' => $theme]);
    }

    /**
     * Why the theme that's set isn't the one in use.
     *
     * @param ThemeException|null $e What's wrong with it now; null when nothing is, so it can be used again
     */
    public function selectedTheme(?ThemeException $e, ?string $id): string
    {
        return $e instanceof ThemeException && null !== $this->titleOf($id)
            ? $this->theme($e, $id).' '.$this->say('The site uses Quire’s built-in templates for now.')
            : $this->say('The theme that was chosen couldn’t be used, so the site uses Quire’s built-in templates for now. Choose a theme below, or ask whoever runs the site for help.');
    }

    /**
     * What became of a change of theme whose rebuild failed.
     *
     * @param string|null $id       The theme someone wanted to use; null for Quire's built-in templates
     * @param string|null $previous The one that was set before
     */
    public function themeRebuild(RebuildFailedException $e, ?string $id, ?string $previous): string
    {
        if (RebuildOutcome::BuiltIn === $e->outcome && !$e->rebuilt) {
            // The previous theme was refused too: what's set, and wasn't rebuilt for, is the built-in templates
            $previous = null;
        }

        $names = [
            'theme' => $this->titleOf($id) ?? $this->say('Quire\'s built-in templates'),
            // A default theme that isn't installed is how a site says it uses the built-in templates
            'previous' => $this->titleOf($previous) ?? $this->say(null === $previous || Themes::DEFAULT === $previous ? 'Quire\'s built-in templates' : 'the previous theme'),
            // The built-in templates are several, which some languages say with other words
            'built_in' => null === $this->titleOf($id) ? 'yes' : 'no',
        ];

        return match (true) {
            !$e->outcome instanceof RebuildOutcome => $this->say('The site couldn’t be rebuilt. Whoever runs the site needs to fix it.'),
            !$e->rebuilt => $this->say('themes.failed.not_rebuilt', $names),
            RebuildOutcome::BuiltIn === $e->outcome => $this->say('themes.failed.built_in', $names),
            default => $this->say('themes.failed.put_back', $names),
        };
    }

    /**
     * @param list<string> $names
     */
    private function extensionRebuild(RebuildFailedException $e, array $names, string $action): string
    {
        $said = ['names' => implode(', ', $names), 'count' => \count($names)];

        return match (true) {
            RebuildOutcome::PutBack === $e->outcome && $e->rebuilt => $this->say('{names} couldn’t be switched on, so {count, plural, one {it’s} other {they’re}} off again. Ask whoever runs the site to find out why.', $said),
            RebuildOutcome::PutBack === $e->outcome => $this->say('{names} couldn’t be switched on, and the site couldn’t be rebuilt. Pages may not work until whoever runs the site has fixed it. Tell them now.', $said),
            RebuildOutcome::Kept === $e->outcome => $this->say('{names} {count, plural, one {is} other {are}} marked as off, but the site couldn’t be rebuilt. Whoever runs the site needs to finish it.', $said).('purge' === $action ? ' '.$this->say('The data is already deleted.') : ''),
            default => $this->say('The site couldn’t be rebuilt. Whoever runs the site needs to fix it.'),
        };
    }

    private function dependency(DependencyException $e, string $title, string $action): string
    {
        $about = $this->titleOf($e->extension) ?? $title;

        if (DependencyProblem::Required === $e->problem && null !== $e->extension) {
            $needing = $this->neededBy($e->extension);

            if ([] === $needing) {
                return $this->general($title, $action);
            }

            return $this->say('purge' === $action
                ? '{title} is needed by {others}. To delete its data, switch off {others} first.'
                : '{title} is needed by {others}. To switch it off, switch off {others} first.', ['title' => $about, 'others' => implode(', ', $needing)]);
        }

        return match ($e->problem) {
            DependencyProblem::NotInstalled => $this->say('{title} needs another extension that isn’t installed. Whoever runs the site can add it.', ['title' => $about]),
            DependencyProblem::CantRun => $this->say('{title} can’t be switched on, because something it needs doesn’t work. Whoever runs the site can fix it.', ['title' => $title]),
            DependencyProblem::FieldInUse => null !== $e->contentType && $this->types->has($e->contentType)
                ? $this->say('{type} uses a field from {title}. Remove the field first.', ['type' => $this->labels->type($this->types->get($e->contentType)), 'title' => $about])
                : $this->say('A content type uses a field from {title}. Remove the field first.', ['title' => $about]),
            default => $this->general($title, $action),
        };
    }

    private function general(string $title, string $action): string
    {
        return 'enable' === $action
            ? $this->say('{title} can’t be switched on at the moment. Ask whoever runs the site to find out why.', ['title' => $title])
            : $this->say('{title} can’t be switched off at the moment. Ask whoever runs the site to find out why.', ['title' => $title]);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string> Their titles; "An extension this site no longer has" for one that's gone
     */
    private function names(array $ids): array
    {
        return array_values(array_unique(array_map(fn (string $id): string => $this->titleOf($id) ?? $this->say('An extension this site no longer has'), $ids)));
    }

    private function titleOf(?string $id): ?string
    {
        return null === $id ? null : ($this->installed->extensionsAndThemes()[$id] ?? null)?->title;
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function say(string $text, array $parameters = []): string
    {
        return $this->translator->trans($text, $parameters, 'quire-admin');
    }
}
