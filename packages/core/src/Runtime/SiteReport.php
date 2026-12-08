<?php

declare(strict_types=1);

namespace Quire\Runtime;

use Composer\InstalledVersions;
use Doctrine\DBAL\Connection;
use Doctrine\Migrations\DependencyFactory;
use Psr\Clock\ClockInterface;
use Quire\Clock\Instant;
use Quire\Database\MigrationsFactory;
use Quire\Extension\Boot\CompileTimeState;
use Quire\Extension\ExtensionManager;
use Quire\Extension\ExtensionManifest;
use Quire\Extension\InstalledExtensions;
use Quire\Extension\State\PinnedState;
use Quire\Health\HealthCheckInterface;
use Quire\Mail\MailSettings;
use Quire\Routing\ShadowedRoutes;
use Quire\Schema\Internal\AdminLayer;
use Quire\Settings\Settings;
use Quire\Storage\Internal\InstalledDisks;
use Quire\Theme\Themes;
use Quire\Translation\Internal\TranslationArtifactsPass;
use Quire\User\Role;
use Quire\User\UserRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Kernel;

/**
 * Everything about a site that the tools managing it need at once: what runs (Quire, PHP, Symfony,
 * extensions, theme), whether it's set up, its database's migrations (Quire's and its extensions', and
 * the site's own), and its health. Parts that need the database say so instead of failing when it
 * can't be reached.
 *
 * @internal
 *
 * @phpstan-type Report array{
 *     contract: int,
 *     quire: array{version: string, reference: ?string},
 *     php: string,
 *     symfony: string,
 *     environment: string,
 *     site: array{title: ?string, locale: ?string, timezone: ?string, url: ?string, installed: ?bool},
 *     extensions: list<array{id: string, package: string, version: string, type: string, status: string, required_by_site: bool}>,
 *     theme: ?string,
 *     storage: list<array{name: string, adapter: string, public: ?bool, location: ?string, in_use: bool}>|null,
 *     migrations: array{executed: ?int, pending: ?int, site: array{executed: ?int, pending: ?int}|null},
 *     health: array{status: string, checks: array<string, array{status: string, message?: string}>},
 *     translations: list<array{name: string, package: ?string, locale: ?string, status: string, reason: ?string, files: list<string>}>,
 *     warnings: list<string>,
 *     errors: list<string>,
 * }
 */
final readonly class SiteReport
{
    /**
     * @param iterable<HealthCheckInterface> $checks
     */
    public function __construct(
        private InstalledExtensions $installed,
        private ExtensionManager $extensions,
        private Themes $themes,
        private Settings $settings,
        private UserRepository $users,
        #[Autowire(service: MigrationsFactory::SERVICE)]
        private DependencyFactory $migrations,
        #[AutowireIterator('quire.health_check')]
        private iterable $checks,
        #[Autowire(param: 'kernel.environment')]
        private string $environment,
        #[Autowire(param: 'router.request_context.base_url')]
        private string $siteUri,
        private InstalledDisks $disks,
        private Connection $connection,
        private PinnedState $pinnedState,
        private ShadowedRoutes $shadowedRoutes,
        private ClockInterface $clock,
        #[Autowire(param: Themes::PINNED_PARAMETER)]
        private bool $pinned = false,
        /** @var list<array{name: string, package: ?string, locale: ?string, status: string, reason: ?string, files: list<string>}> */
        #[Autowire(param: TranslationArtifactsPass::ARTIFACTS)]
        private array $translations = [],
        // The site's own (doctrine:migrations:migrate), when the app has DoctrineMigrationsBundle
        #[Autowire(service: 'doctrine.migrations.dependency_factory')]
        private ?DependencyFactory $siteMigrations = null,
        /** @var list<string> Content types made in the admin that the build left out, and why */
        #[Autowire(param: AdminLayer::PROBLEMS_PARAMETER)]
        private array $schemaProblems = [],
        /** @var iterable<SiteWarningsInterface> */
        #[AutowireIterator(SiteWarningsInterface::TAG)]
        private iterable $extensionWarnings = [],
    ) {
    }

    /**
     * @return Report
     */
    public function report(): array
    {
        $resolved = $this->extensions->resolve();
        $required = $this->extensions->requiredBySite();

        return [
            'contract' => ServerContract::VERSION,
            'quire' => [
                'version' => InstalledVersions::isInstalled('quire/core') ? (InstalledVersions::getPrettyVersion('quire/core') ?? 'unknown') : 'unknown',
                'reference' => InstalledVersions::isInstalled('quire/core') ? InstalledVersions::getReference('quire/core') : null,
            ],
            'php' => \PHP_VERSION,
            'symfony' => Kernel::VERSION,
            'environment' => $this->environment,
            'site' => [
                'title' => $this->attempt(fn (): string => $this->settings->getString('site.title')),
                'locale' => $this->attempt(fn (): string => $this->settings->getString('site.locale')),
                'timezone' => $this->attempt(fn (): string => $this->settings->getString('site.timezone')),
                'url' => '' === $this->siteUri ? null : $this->siteUri,
                'installed' => $this->attempt(fn (): bool => [] !== $this->users->all(Role::ADMIN, 1)),
            ],
            'extensions' => array_map(static fn (ExtensionManifest $manifest): array => [
                'id' => $manifest->id,
                'package' => $manifest->packageName,
                'version' => $manifest->version,
                'type' => strtolower($manifest->type->name),
                'status' => match (true) {
                    $resolved->isRunning($manifest->id) => 'enabled',
                    isset($resolved->broken[$manifest->id]) => 'broken',
                    default => 'disabled',
                },
                'required_by_site' => \in_array($manifest->id, $required, true),
            ], array_values($this->installed->all())),
            'theme' => $this->attempt(fn (): ?string => $this->themes->active()?->id),
            // Where its stored files are, for tools that copy a site: a copy on the original's bucket
            // would change the original's files. Null when the disks can't be read (the warnings say why).
            'storage' => $this->attempt($this->storage(...)),
            'migrations' => [
                ...$this->migrations($this->migrations),
                // Apart from Quire's: a tool that decides whether an update changed the database counts both
                'site' => $this->siteMigrations instanceof DependencyFactory ? $this->migrations($this->siteMigrations) : null,
            ],
            'health' => $this->health(),
            // The language packages installed, each loaded or ignored with why
            'translations' => $this->translations,
            'warnings' => $this->warnings(),
            // What's wrong with the site while it still serves: it doesn't fail its health check
            'errors' => $this->errors(),
        ];
    }

    /**
     * @return array{executed: ?int, pending: ?int}
     */
    private function migrations(DependencyFactory $migrations): array
    {
        return [
            'executed' => $this->attempt(static fn (): int => \count($migrations->getMetadataStorage()->getExecutedMigrations()->getItems())),
            'pending' => $this->attempt(static fn (): int => \count($migrations->getMigrationStatusCalculator()->getNewMigrations())),
        ];
    }

    /**
     * Every disk the site has files on: those in use, a disabled extension's (where the site placed it,
     * or where it is without configuration), and those the site placed that no extension declares.
     *
     * @return list<array{name: string, adapter: string, public: ?bool, location: ?string, in_use: bool}> By name
     */
    private function storage(): array
    {
        $all = $this->disks->all();
        $disks = [];

        foreach ($all->names() as $name) {
            $disk = $all->get($name);
            $disks[$name] = ['name' => $name, 'adapter' => $disk->adapter, 'public' => $disk->public, 'location' => $disk->location, 'in_use' => true];
        }

        foreach ($all->dormant() as $name) {
            $disks[$name] ??= ['name' => $name, 'adapter' => $all->dormantAdapter($name), 'public' => null, 'location' => null, 'in_use' => false];
        }

        ksort($disks);

        return array_values($disks);
    }

    /**
     * @return array{status: string, checks: array<string, array{status: string, message?: string}>}
     */
    private function health(): array
    {
        $healthy = true;
        $checks = [];

        foreach ($this->checks as $check) {
            $status = $check->check();
            $healthy = $healthy && $status->healthy;
            $checks[$check->name()] = ['status' => $status->healthy ? 'ok' : 'fail'] + (null === $status->message ? [] : ['message' => $status->message]);
        }

        return ['status' => $healthy ? 'ok' : 'fail', 'checks' => $checks];
    }

    /**
     * For people managing the site: what's broken while the site still serves, e.g. content types left
     * out of a pinned build. Not in the health report, so a load balancer keeps sending visitors.
     *
     * @return list<string>
     */
    private function errors(): array
    {
        if (!$this->pinned) {
            return [];
        }

        try {
            $documents = \count(CompileTimeState::schemaHeadIn($this->connection)[1]);
        } catch (\Throwable $e) {
            return [\sprintf('Whether content types were made in the admin couldn\'t be checked (%s).', $e::class)];
        }

        return match ($documents) {
            0 => [],
            1 => ['The site is pinned ("quire.extensions.pinned"), so the content type made in the admin isn\'t built and its items can\'t be shown or edited. Stop pinning, or move it into the site\'s code.'],
            default => [\sprintf('The site is pinned ("quire.extensions.pinned"), so the %d content types made in the admin aren\'t built and their items can\'t be shown or edited. Stop pinning, or move them into the site\'s code.', $documents)],
        };
    }

    /**
     * For people managing the site: what works, but likely not as they meant it. Not in the public
     * health report, which runs no extension's code and names no configuration. Advisory, so it never
     * fails the report a server relies on.
     *
     * @return list<string>
     */
    private function warnings(): array
    {
        try {
            $warnings = array_map(
                static fn (string $disk): string => \sprintf('"quire.storage.disks.%s" places a disk that no installed extension declares, so it isn\'t used. Set its "public" to make it a disk of the site\'s own, or remove it.', $disk),
                $this->disks->placedButUndeclared(),
            );
        } catch (\Throwable $e) {
            $warnings = [\sprintf('The storage disks couldn\'t be checked (%s): run "bin/console quire:storage:list" to see them.', $e::class)];
        }

        try {
            if (!$this->pinned && [] !== $this->users->all(Role::ADMIN, 1) && $this->pinnedState->mayHaveLostPinnedState()) {
                $warnings[] = 'No extension was ever enabled on this site, not even the admin interface. If it was pinned ("quire.extensions.pinned") before Quire 0.3.1, what it ran pinned wasn\'t carried over: enable its extensions with "bin/console quire:extension:enable" and choose its theme with "bin/console quire:theme:use" (see "Stop pinning" in docs/extensions.md).';
            }
        } catch (\Throwable $e) {
            $warnings[] = \sprintf('Whether the site lost what it ran pinned couldn\'t be checked (%s).', $e::class);
        }

        foreach ($this->schemaProblems as $problem) {
            $warnings[] = \sprintf('Something made in the admin (a content type or form) isn\'t built, so it can\'t be used (%s). Enable what it needs again, or change it in the admin.', $problem);
        }

        try {
            if ($this->schemaStepOpenForADay()) {
                $warnings[] = 'A change to the schema made in the admin has been moving data for more than a day. Check that background jobs run ("bin/console messenger:consume"), and look for errors in the log: the change finishes on its own once they do.';
            }
        } catch (\Throwable $e) {
            $warnings[] = \sprintf('Whether changes to the schema finished moving their data couldn\'t be checked (%s).', $e::class);
        }

        $from = $this->settings->get(MailSettings::FROM);

        if ('' === $this->siteUri && (!\is_string($from) || '' === trim($from))) {
            $warnings[] = 'Neither the site\'s address (DEFAULT_URI) nor the sender ("quire.mail.from") is set, so emails sent outside a request (the worker, the console) come from noreply@localhost, which mail providers reject. Set either.';
        }

        if ('' === $this->siteUri) {
            $warnings[] = 'The site\'s address isn\'t set (DEFAULT_URI, "framework.router.default_uri"), so canonical URLs name whatever host a visitor used, and a sitemap (quire/seo) isn\'t served. Set it to the address the site is found at, e.g. "https://example.com".';
        }

        try {
            foreach ($this->shadowedRoutes->paths() as $path) {
                $warnings[] = \sprintf('The file public%1$s is served instead of the page at %1$s that Quire or an extension makes. Delete it, unless it\'s meant to replace that page.', $path);
            }
        } catch (\Throwable $e) {
            $warnings[] = \sprintf('Whether files in public/ hide pages couldn\'t be checked (%s).', $e::class);
        }

        foreach ($this->translations as $artifact) {
            if ('loaded' !== $artifact['status']) {
                $warnings[] = \sprintf('The language package "%s" isn\'t loaded: %s', $artifact['name'], $artifact['reason']);
            }
        }

        foreach ($this->extensionWarnings as $source) {
            try {
                array_push($warnings, ...$source->warnings());
            } catch (\Throwable $e) {
                $warnings[] = \sprintf('An extension\'s warnings couldn\'t be checked (%s, %s).', $source::class, $e::class);
            }
        }

        return $warnings;
    }

    /**
     * What needs the database, or null when it can't be read (the health checks say why).
     *
     * @template T
     *
     * @param \Closure(): T $read
     *
     * @return T|null
     */
    private function attempt(\Closure $read): mixed
    {
        try {
            return $read();
        } catch (\Throwable) {
            return null;
        }
    }

    private function schemaStepOpenForADay(): bool
    {
        return true === $this->connection->fetchOne(
            "SELECT EXISTS (SELECT 1 FROM quire.schema_revision WHERE status = 'applied' AND applied_at < ? AND jsonb_path_exists(steps, '$[*] ? (@.phase == \"data\" || @.phase == \"contract\")'))",
            [$this->clock->now()->modify('-1 day')->format(Instant::SQL)],
        );
    }
}
