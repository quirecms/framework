<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Quire\QuireBundle;
use Quire\Testing\TestInstallation;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * A site of its own (its composer.json and extend.php in $projectDir), built pinned to $enabled, for tests
 * of what a site declares.
 */
final class SiteKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param list<string> $enabled
     */
    public function __construct(
        private readonly string $projectDir,
        private readonly array $enabled,
    ) {
        parent::__construct('test', true);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new DoctrineBundle();
        yield new SecurityBundle();
        yield new QuireBundle();
    }

    public function getProjectDir(): string
    {
        return $this->projectDir;
    }

    public function getCacheDir(): string
    {
        return $this->projectDir.'/var/cache';
    }

    public function getLogDir(): string
    {
        return $this->projectDir.'/var/log';
    }

    protected function getContainerClass(): string
    {
        return 'QuireSiteTestContainer_'.substr(hash('xxh128', $this->projectDir), 0, 16);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'site-test',
            'test' => true,
            'http_method_override' => false,
            'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'mailer' => ['dsn' => 'null://null'],
        ]);
        $container->extension('twig', ['strict_variables' => true]);
        $container->extension('security', ['firewalls' => ['main' => [
            'lazy' => true,
            'provider' => 'quire_users',
            'form_login' => ['login_path' => 'quire_login', 'check_path' => 'quire_login', 'enable_csrf' => true],
        ]]]);
        $container->extension('doctrine', ['dbal' => ['url' => '%env(resolve:DATABASE_URL)%', 'dbname_suffix' => '_test']]);
        $container->extension('quire', [
            'storage' => ['root' => '%kernel.project_dir%/var/storage'],
            'extensions' => [
                'pinned' => true,
                'enabled' => $this->enabled,
                'installed_json' => TestInstallation::writeInstalledJson($this->getCacheDir()),
            ],
        ]);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import('@QuireBundle/config/routes.php');
    }
}
