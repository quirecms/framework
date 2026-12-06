<?php

declare(strict_types=1);

namespace Quire\Routing;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\RouterInterface;

/**
 * Routes a file in the public directory takes: the web server serves a file there before the
 * application sees the request, so a static robots.txt or sitemap.xml left from before replaces the
 * page Quire makes.
 *
 * @internal
 */
final readonly class ShadowedRoutes
{
    public function __construct(
        private RouterInterface $router,
        #[Autowire('%kernel.project_dir%/public')]
        private string $publicDirectory,
    ) {
    }

    /**
     * @return list<string> The paths, e.g. "/robots.txt"
     */
    public function paths(): array
    {
        $paths = [];

        foreach ($this->router->getRouteCollection() as $route) {
            $path = $route->getPath();
            $methods = $route->getMethods();

            if ('/' === $path || str_contains($path, '{') || ([] !== $methods && !\in_array('GET', $methods, true))) {
                continue;
            }

            if (is_file($this->publicDirectory.$path)) {
                $paths[] = $path;
            }
        }

        return array_values(array_unique($paths));
    }
}
