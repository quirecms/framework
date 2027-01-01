<?php

declare(strict_types=1);

namespace Quire\Admin\Controller;

use Quire\Admin\Extend\Admin;
use Quire\Admin\Navigation\AdminMenu;
use Quire\Admin\Preferences\UnderTheHood;
use Quire\Admin\Security\ConfirmGuard;
use Quire\Admin\Site\AdminStaysOnException;
use Quire\Admin\Site\Refusals;
use Quire\Extension\Contributions;
use Quire\Extension\Exception\DependencyException;
use Quire\Extension\Exception\ExtensionRequiredBySiteException;
use Quire\Extension\Exception\ExtensionStateException;
use Quire\Extension\Exception\UnknownExtensionException;
use Quire\Extension\ExtensionContributions;
use Quire\Extension\ExtensionManager;
use Quire\Extension\ExtensionManifest;
use Quire\Extension\ExtensionSwitcher;
use Quire\Extension\InstalledExtensions;
use Quire\Extension\Rebuild\RebuildFailedException;
use Quire\Permission\Exception\MissingAbilityException;
use Quire\Translation\Labels;
use Symfony\Bundle\SecurityBundle\Security;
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
 * The installed extensions: enabling, disabling and purging them, each after a page that says what else
 * it changes, through the same service as quire:extension:enable and quire:extension:disable.
 *
 * @internal
 */
final readonly class ExtensionsController
{
    public const string ABILITY = 'quire.extensions.manage';

    public const array ACTIONS = ['enable', 'disable', 'purge'];

    private const string CSRF_TOKEN = 'quire_admin_site';

    public function __construct(
        private InstalledExtensions $installed,
        private ExtensionManager $extensions,
        private ExtensionSwitcher $switcher,
        private Security $security,
        private UrlGeneratorInterface $urls,
        private CsrfTokenManagerInterface $csrf,
        private TranslatorInterface $translator,
        private Environment $twig,
        private ExtensionContributions $contributions,
        private ConfirmGuard $confirmation,
        private AdminMenu $menu,
        private Refusals $refusals,
        private UnderTheHood $hood,
    ) {
    }

    /**
     * What an extension adds, as people say it: "2 content types", "3 settings", "admin pages"….
     *
     * @return list<string>
     */
    private function adds(Contributions $contributions): array
    {
        $counts = [
            'content types' => \count($contributions->contentTypes),
            'fields' => \count($contributions->fields),
            'kind groups' => \count($contributions->kindGroups),
            'field types' => \count($contributions->fieldTypes),
            'settings' => \count($contributions->settings),
            'preferences' => \count($contributions->preferences),
            'roles' => \count($contributions->roles),
            'abilities' => \count($contributions->abilities),
            'site pages' => $contributions->routes['site'] ?? 0,
            'admin pages' => $contributions->routes['admin'] ?? 0,
            'checks' => \count($contributions->checks),
            'actions' => \count($contributions->actions),
            'scheduled tasks' => \count($contributions->scheduled),
        ];
        $adds = [];

        foreach (array_filter($counts, static fn (int $count): bool => $count > 0) as $what => $count) {
            $adds[] = $this->translator->trans('adds.'.str_replace(' ', '_', $what), ['count' => $count], 'quire-admin');
        }

        if ($contributions->migrations) {
            $adds[] = $this->translator->trans('data of its own', [], 'quire-admin');
        }

        return $adds;
    }

    /**
     * What it does, in the extension's own words ("extension.does" among its texts); without them, as its
     * package describes it.
     */
    private function does(ExtensionManifest $manifest): ?string
    {
        $said = $this->translator->trans('extension.does', [], Labels::domainOf($manifest->id));

        return 'extension.does' === $said ? $manifest->description : $said;
    }

    public function __invoke(): Response
    {
        $this->assertAllowed();
        $resolved = $this->extensions->resolve();
        $extensions = array_map(fn (ExtensionManifest $manifest): array => [
            'manifest' => $manifest,
            'status' => match (true) {
                $resolved->isRunning($manifest->id) => 'enabled',
                isset($resolved->broken[$manifest->id]) => 'broken',
                default => 'disabled',
            },
            'problem' => isset($resolved->broken[$manifest->id]) ? $this->refusals->broken() : null,
            'problem_detail' => $resolved->broken[$manifest->id] ?? null,
            // Without the admin there would be nothing here to switch it on with
            'required_by_site' => Admin::EXTENSION === $manifest->id || \in_array($manifest->id, $this->extensions->requiredBySite(), true),
            'needed_by' => $this->refusals->neededBy($manifest->id),
            'does' => $this->does($manifest),
            // What it adds is known from what runs; a developer detail
            'adds' => $resolved->isRunning($manifest->id) ? $this->adds($this->contributions->of($manifest->id)) : [],
            // The admin is where they are
            'where' => Admin::EXTENSION === $manifest->id ? [] : $this->menu->of($manifest->id),
        ], array_values($this->installed->all()));

        usort($extensions, static fn (array $a, array $b): int => $a['manifest']->title <=> $b['manifest']->title);

        return new Response($this->twig->render('@quire_admin/site/extensions.html.twig', [
            'extensions' => $extensions,
            'missing' => $resolved->missing,
            'read_only' => null === $this->extensions->readOnlyReason() ? null : $this->refusals->extensionsReadOnly(),
            'read_only_detail' => $this->extensions->readOnlyReason(),
        ]));
    }

    /**
     * What the action changes, to confirm.
     */
    public function confirm(Request $request, string $id, string $action): Response
    {
        $this->assertAllowed();
        $manifest = $this->manifest($id);
        // An extension's code runs on the site: confirmed it's them first
        $confirm = $this->confirmation->required($request);

        if ($confirm instanceof RedirectResponse) {
            return $confirm;
        }

        try {
            $plan = $this->plan($id, $action);
        } catch (UnknownExtensionException|DependencyException|ExtensionStateException|ExtensionRequiredBySiteException|AdminStaysOnException $e) {
            return $this->confirmPage($manifest, $action, [], $this->refusals->extension($e, $id, $action), $e->getMessage());
        }

        return 'purge' === $action
            ? $this->confirmPage($manifest, $action, $plan, $this->refusals->purge($plan), $this->switcher->purgeProblem($plan))
            : $this->confirmPage($manifest, $action, $plan);
    }

    public function act(Request $request, string $id, string $action): Response
    {
        $this->assertAllowed();
        $manifest = $this->manifest($id);

        if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form expired. Reload the page and try again.');
        }

        $confirm = $this->confirmation->required($request, $this->urls->generate('quire_admin_extension_confirm', ['id' => $id, 'action' => $action]));

        if ($confirm instanceof RedirectResponse) {
            return $confirm;
        }

        if ('purge' === $action && Admin::EXTENSION !== $id && mb_strtolower($manifest->title) !== mb_strtolower(trim($request->request->getString('confirm')))) {
            return $this->confirmPage($manifest, $action, $this->plan($id, $action), status: Response::HTTP_UNPROCESSABLE_ENTITY, error: $this->translator->trans('Type the extension’s name to confirm that its data is deleted.', [], 'quire-admin'));
        }

        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);
        $log = '';
        $output = static function (string $text) use (&$log): void {
            $log .= $text;
        };
        $plan = [];

        try {
            $plan = $this->plan($id, $action);
            $done = 'enable' === $action ? $this->switcher->enable([$id], $output) : $this->switcher->disable([$id], 'purge' === $action, $output);
            $session->getFlashBag()->add('success', $this->translator->trans('extensions.done.'.$action, ['names' => implode(', ', array_map(fn (string $done): string => $this->installed->all()[$done]->title ?? $done, $done))], 'quire-admin'));
        } catch (UnknownExtensionException|DependencyException|ExtensionStateException|ExtensionRequiredBySiteException|AdminStaysOnException|RebuildFailedException $e) {
            $session->getFlashBag()->add('error', $this->refusals->extension($e, $id, $action, $plan).($this->hood->isOn() ? ' ('.$e->getMessage().')' : ''));
        }

        return new RedirectResponse($this->urls->generate('quire_admin_extensions'), Response::HTTP_SEE_OTHER);
    }

    /**
     * @return list<string> The IDs of the extensions the action changes
     */
    private function plan(string $id, string $action): array
    {
        // Before what needs it: switching those off first wouldn't help
        if ('enable' !== $action && Admin::EXTENSION === $id) {
            throw $this->adminStaysOn();
        }

        return 'enable' === $action
            ? array_map(static fn (ExtensionManifest $manifest): string => $manifest->id, $this->extensions->planEnable([$id]))
            : $this->extensions->planDisable([$id]);
    }

    private function adminStaysOn(): \RuntimeException
    {
        $readOnly = $this->extensions->readOnlyReason();

        if (null !== $readOnly) {
            return new ExtensionStateException($readOnly);
        }

        if (\in_array(Admin::EXTENSION, $this->extensions->requiredBySite(), true)) {
            return new ExtensionRequiredBySiteException([Admin::EXTENSION]);
        }

        $ids = [Admin::EXTENSION];

        // What needs it, and what needs that
        for ($i = 0; $i < \count($ids); ++$i) {
            foreach ($this->installed->all() as $manifest) {
                if ($this->extensions->isEnabled($manifest->id) && \in_array($ids[$i], $manifest->requires, true) && !\in_array($manifest->id, $ids, true)) {
                    $ids[] = $manifest->id;
                }
            }
        }

        return new AdminStaysOnException($ids, array_values(array_intersect($ids, $this->extensions->requiredBySite())));
    }

    /**
     * @param list<string> $plan
     * @param string|null  $problem Why it can't be done
     * @param string|null  $detail  The same for whoever runs the site, with IDs: a developer detail
     */
    private function confirmPage(ExtensionManifest $manifest, string $action, array $plan, ?string $problem = null, ?string $detail = null, int $status = Response::HTTP_OK, ?string $error = null): Response
    {
        $titles = [];
        $readOnly = $this->extensions->readOnlyReason();

        if (null === $problem && null !== $readOnly) {
            [$problem, $detail] = [$this->refusals->extensionsReadOnly(), $readOnly];
        }

        foreach ($plan as $planned) {
            $titles[$planned] = $this->installed->all()[$planned]->title ?? $planned;
        }

        return new Response($this->twig->render('@quire_admin/site/extension_confirm.html.twig', [
            'extension' => $manifest,
            'action' => $action,
            'plan' => $titles,
            'does' => $this->does($manifest),
            'adds' => 'disable' === $action ? $this->adds($this->contributions->of($manifest->id)) : [],
            'others' => array_diff_key($titles, [$manifest->id => true]),
            'problem' => $problem,
            'problem_detail' => $detail,
            'error' => $error,
        ]), $status);
    }

    private function manifest(string $id): ExtensionManifest
    {
        return $this->installed->all()[$id] ?? throw new NotFoundHttpException(\sprintf('No extension "%s" is installed.', $id));
    }

    private function assertAllowed(): void
    {
        if (!$this->security->isGranted(self::ABILITY)) {
            throw MissingAbilityException::of(self::ABILITY, $this->translator->trans('Managing extensions takes the right to do so.', [], 'quire-admin'));
        }
    }
}
