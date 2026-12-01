<?php

declare(strict_types=1);

namespace Quire\Tests\Theme;

use PHPUnit\Framework\TestCase;
use Quire\Extend\Views;
use Quire\Theme\Internal\TemplatePathsPass;
use Quire\Theme\Themes;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The order in which Twig looks for a bundle's templates: the site's overrides, then each theme's, the
 * active theme's first and the themes it inherits from after it, closest first, then the bundle's own.
 */
final class TemplatePathsPassTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/quire-template-paths-'.bin2hex(random_bytes(4));

        foreach (['site', 'themes/child/templates', 'themes/parent/templates', 'themes/grandparent/templates', 'bundle'] as $directory) {
            mkdir($this->root.'/'.$directory, 0o777, true);
        }
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }

    public function testTheActiveThemesErrorPagesWinOverTheThemesItInheritsFrom(): void
    {
        $this->overrides('site', 'TwigBundle');
        $this->overrides('themes/child/templates', 'TwigBundle');
        $this->overrides('themes/parent/templates', 'TwigBundle');
        $this->overrides('themes/grandparent/templates', 'TwigBundle');

        // As TwigBundle sets it up: the site's overrides; TwigBundle has no templates of its own.
        $paths = $this->paths('Twig', [['addPath', [$this->root.'/site/bundles/TwigBundle', 'Twig']]]);

        self::assertSame([
            $this->root.'/site/bundles/TwigBundle',
            $this->root.'/themes/child/templates/bundles/TwigBundle',
            $this->root.'/themes/parent/templates/bundles/TwigBundle',
            $this->root.'/themes/grandparent/templates/bundles/TwigBundle',
        ], $paths);
    }

    public function testThemesOverridesComeBeforeTheBundlesOwnTemplates(): void
    {
        $this->overrides('themes/child/templates', 'AcmeBundle');
        $this->overrides('themes/grandparent/templates', 'AcmeBundle');

        $paths = $this->paths('Acme', [['addPath', [$this->root.'/bundle', 'Acme']]]);

        self::assertSame([
            $this->root.'/themes/child/templates/bundles/AcmeBundle',
            $this->root.'/themes/grandparent/templates/bundles/AcmeBundle',
            $this->root.'/bundle',
        ], $paths);
    }

    private function overrides(string $templates, string $bundle): void
    {
        mkdir($this->root.'/'.$templates.'/bundles/'.$bundle, 0o777, true);
    }

    /**
     * @param list<array{0: string, 1: list<mixed>}> $calls What TwigBundle set up
     *
     * @return list<mixed> The namespace's paths, in the order Twig looks in them
     */
    private function paths(string $namespace, array $calls): array
    {
        $container = new ContainerBuilder();
        $container->setDefinition('twig.loader.native_filesystem', new Definition()->setMethodCalls($calls));
        $container->setParameter('twig.default_path', $this->root.'/site');
        $container->setParameter(Views::PARAMETER, []);
        $container->setParameter(Themes::CHAIN_PARAMETER, [
            ['id' => 'acme-child', 'path' => $this->root.'/themes/child'],
            ['id' => 'acme-parent', 'path' => $this->root.'/themes/parent'],
            ['id' => 'acme-grandparent', 'path' => $this->root.'/themes/grandparent'],
        ]);

        new TemplatePathsPass()->process($container);

        $paths = [];
        /** @var list<array{0: string, 1: list<mixed>}> $set */
        $set = $container->getDefinition('twig.loader.native_filesystem')->getMethodCalls();

        foreach ($set as [$method, $arguments]) {
            if ('addPath' === $method && ($arguments[1] ?? null) === $namespace) {
                $paths[] = $arguments[0];
            }
        }

        return $paths;
    }
}
