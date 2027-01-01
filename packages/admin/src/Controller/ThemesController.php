<?php

declare(strict_types=1);

namespace Quire\Admin\Controller;

use Quire\Admin\Preferences\UnderTheHood;
use Quire\Admin\Security\ConfirmGuard;
use Quire\Admin\Site\Refusals;
use Quire\Extension\ExtensionManifest;
use Quire\Extension\Rebuild\RebuildFailedException;
use Quire\Permission\Exception\MissingAbilityException;
use Quire\Theme\Exception\ThemeException;
use Quire\Theme\Navigation\Menu\Menus;
use Quire\Theme\Navigation\Menu\MenuTree;
use Quire\Theme\Navigation\Menu\StoredMenu;
use Quire\Theme\ThemeChecks;
use Quire\Theme\ThemePreview;
use Quire\Theme\Themes;
use Quire\Theme\ThemeSwitcher;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The installed themes, and changing the site's: what quire:theme:use does, through the same service.
 *
 * @internal
 */
final readonly class ThemesController
{
    public const string ABILITY = 'quire.themes.manage';

    private const string CSRF_TOKEN = 'quire_admin_site';

    public function __construct(
        private Themes $themes,
        private ThemeSwitcher $switcher,
        private Security $security,
        private UrlGeneratorInterface $urls,
        private CsrfTokenManagerInterface $csrf,
        private TranslatorInterface $translator,
        private Environment $twig,
        private ThemePreview $preview,
        private ConfirmGuard $confirm,
        private ThemeChecks $checks,
        private Menus $menus,
        private Refusals $refusals,
        private UnderTheHood $hood,
    ) {
    }

    public function __invoke(): Response
    {
        $this->assertAllowed();
        $installed = $this->themes->installed();
        $stored = $this->stored();
        $themes = [];

        foreach ($installed as $id => $theme) {
            try {
                $this->themes->check($id);
                [$problem, $detail] = [null, null];
            } catch (ThemeException $e) {
                [$problem, $detail] = [$this->refusals->theme($e, $id), $e->getMessage()];
            }

            $themes[] = [
                'manifest' => $theme,
                // One that isn't installed has no name: the problem says it's missing
                'parent' => null === $theme->parent ? null : ($installed[$theme->parent] ?? null)?->title,
                'active' => $id === $this->themes->active()?->id,
                'problem' => $problem,
                'problem_detail' => $detail,
                // What "quire:theme:lint" finds, for every theme before it's used: e.g. a load before
                // consent. Checks that run a theme's code run only for the theme in use.
                'checks' => null === $problem ? $this->checks->run($id, inUse: $id === $this->themes->active()?->id) : null,
                'screenshot' => null !== $this->screenshotFile($theme),
                // Already the site's look: nothing to preview.
                'preview' => $id === $this->themes->active()?->id ? null : $this->preview->reason($id),
                // The site's menus it doesn't draw: kept, for a theme that does
                'menus_not_shown' => $id === $this->themes->active()?->id ? [] : $this->menusNotShownBy($id, $stored),
            ];
        }

        usort($themes, static fn (array $a, array $b): int => [!$a['active'], $a['manifest']->title] <=> [!$b['active'], $b['manifest']->title]);

        return new Response($this->twig->render('@quire_admin/site/themes.html.twig', [
            'themes' => $themes,
            'builtin' => !$this->themes->active() instanceof ExtensionManifest,
            'builtin_menus_not_shown' => $this->themes->active() instanceof ExtensionManifest ? $this->menusNotShownBy(null, $stored) : [],
            'problem' => null === $this->themes->problem() ? null : $this->selectedProblem(),
            'problem_detail' => $this->themes->problem(),
            'read_only' => null === $this->themes->readOnlyReason() ? null : $this->refusals->themeReadOnly(),
            'read_only_detail' => $this->themes->readOnlyReason(),
        ]));
    }

    public function use(Request $request): RedirectResponse
    {
        $this->assertAllowed();

        if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form expired. Reload the page and try again.');
        }

        // A theme's code runs on the site: confirmed it's them first
        $confirm = $this->confirm->required($request, $this->urls->generate('quire_admin_themes'));

        if ($confirm instanceof RedirectResponse) {
            return $confirm;
        }

        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);
        $id = $request->request->getString('theme');
        $id = '' === $id ? null : $id;
        $previous = $this->themes->selected();
        $title = null === $id ? null : ($this->themes->installed()[$id] ?? null)?->title;

        try {
            $hidden = $this->menusNotShownBy($id, $this->stored());
            $this->switcher->use($id, static function (): void {});

            if ([] !== $hidden) {
                $session->getFlashBag()->add('warning', $this->translator->trans('{menus} {count, plural, one {isn’t} other {aren’t}} shown by this theme: kept, and shown again with a theme that has {count, plural, one {that menu} other {those menus}}.', ['menus' => implode(', ', $hidden), 'count' => \count($hidden)], 'quire-admin'));
            }

            $session->getFlashBag()->add('success', null === $id
                ? $this->translator->trans('The site uses Quire\'s built-in templates now.', [], 'quire-admin')
                : $this->translator->trans('The site uses “{theme}” now.', ['theme' => $title ?? $id], 'quire-admin'));
        } catch (ThemeException|RebuildFailedException $e) {
            $session->getFlashBag()->add('error', ($e instanceof ThemeException ? $this->refusals->theme($e, $id) : $this->refusals->themeRebuild($e, $id, $previous)).($this->hood->isOn() ? ' ('.$e->getMessage().')' : ''));
        }

        return new RedirectResponse($this->urls->generate('quire_admin_themes'), Response::HTTP_SEE_OTHER);
    }

    /**
     * Why the theme that's set isn't in use: what's wrong with it now, as the build kept only a message.
     */
    private function selectedProblem(): string
    {
        $id = $this->themes->selected();

        try {
            if (null !== $id) {
                $this->themes->check($id);
            }

            return $this->refusals->selectedTheme(null, $id);
        } catch (ThemeException $e) {
            return $this->refusals->selectedTheme($e, $id);
        }
    }

    /**
     * A theme's screenshot (see "extra.quire.theme.screenshot" of its composer.json).
     */
    public function screenshot(string $id): BinaryFileResponse
    {
        $this->assertAllowed();
        $theme = $this->themes->installed()[$id] ?? throw new NotFoundHttpException(\sprintf('No theme "%s" is installed.', $id));
        $file = $this->screenshotFile($theme) ?? throw new NotFoundHttpException(\sprintf('The theme "%s" has no screenshot.', $id));
        $response = new BinaryFileResponse($file, headers: ['Cache-Control' => 'private, max-age=86400']);
        $response->setAutoEtag();

        return $response;
    }

    /**
     * The theme's screenshot file, when it has one: an image inside the theme's directory.
     */
    private function screenshotFile(ExtensionManifest $theme): ?string
    {
        $path = $theme->screenshotPath();
        $real = null === $path ? false : realpath($path);
        $root = realpath($theme->path);

        return false !== $real && false !== $root && str_starts_with($real, $root.\DIRECTORY_SEPARATOR) && 1 === preg_match('/\.(png|jpe?g|webp)$/i', $real) ? $real : null;
    }

    /**
     * @param string|null               $id     The theme's ID; null for the built-in templates, which draw no menus
     * @param array<string, StoredMenu> $stored The menus someone made
     *
     * @return list<string> What the site's menus it doesn't draw are called, by the theme in use where it draws them
     */
    private function menusNotShownBy(?string $id, array $stored): array
    {
        $drawn = null === $id ? [] : $this->themes->menus($id);
        $labels = $this->themes->menus();
        $stored = array_filter($stored, static fn (StoredMenu $menu): bool => !isset($drawn[$menu->name]));

        return array_values(array_map(static fn (StoredMenu $menu): string => $labels[$menu->name]->label ?? $menu->name, $stored));
    }

    /**
     * @return array<string, StoredMenu> The menus someone made
     */
    private function stored(): array
    {
        return array_filter($this->menus->all(), static fn (StoredMenu $menu): bool => $menu->published instanceof MenuTree || $menu->draft instanceof MenuTree);
    }

    private function assertAllowed(): void
    {
        if (!$this->security->isGranted(self::ABILITY)) {
            throw MissingAbilityException::of(self::ABILITY, $this->translator->trans('Changing the site\'s theme takes the right to do so.', [], 'quire-admin'));
        }
    }
}
