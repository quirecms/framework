<?php

declare(strict_types=1);

namespace Quire\Extend;

use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

/**
 * What an extender can see and change while the container is being built.
 *
 * @api
 */
final readonly class ExtenderContext
{
    /** ID used for the site's own extend.php in the project root. */
    public const string SITE = 'site';

    /** ID used for extenders that Quire's core applies before any extension. */
    public const string CORE = 'core';

    /** ID used for the schema changes made in the admin, which run after the site's own extend.php. */
    public const string ADMIN = 'admin';

    /**
     * @internal Created by Quire for each extension
     *
     * @param string       $id        ID of the extension being loaded, or {@see SITE}
     * @param string       $path      Root directory of the extension (or of the project, for the site)
     * @param list<string> $bootOrder IDs of the extensions that run, in boot order
     * @param bool         $theme     Whether this is a theme's extend.php
     * @param list<string> $requires  IDs of the extensions the extension requires (its manifest's)
     */
    public function __construct(
        public string $id,
        public string $path,
        private ContainerBuilder $container,
        private array $bootOrder,
        public bool $theme = false,
        public array $requires = [],
    ) {
    }

    /**
     * Whether an extension is enabled and able to run. Use it for integrations with optional extensions.
     */
    public function isEnabled(string $id): bool
    {
        return \in_array($id, $this->bootOrder, true);
    }

    /**
     * The container being built. An escape hatch for what extenders don't cover; prefer extenders.
     */
    public function container(): ContainerBuilder
    {
        return $this->container;
    }

    /**
     * Returns the service definition for a class, registering it (autowired and autoconfigured) when
     * it doesn't exist yet.
     *
     * @param class-string $class
     */
    public function service(string $class): Definition
    {
        // One left out of autoloading has a definition too, which Symfony drops: naming it here asks for it
        if ($this->container->hasDefinition($class) && !$this->container->getDefinition($class)->hasTag('container.excluded')) {
            return $this->container->getDefinition($class);
        }

        return $this->container->register($class, $class)
            ->setAutowired(true)
            ->setAutoconfigured(true);
    }

    /**
     * @internal Registers every class of a directory as a service, like {@see PhpFileLoader::registerClasses()},
     * except that a class that already has a definition keeps it: an extender's, with its tags (a check, a
     * listener, a controller). Symfony's loader would replace it, dropping its tags, so the order of an
     * extension's extenders would decide whether its services work. The kept definition gets the prototype's
     * tags and visibility (a controller's).
     *
     * @param list<string> $exclude
     */
    public function registerClasses(Definition $prototype, string $namespace, string $directory, array $exclude = []): void
    {
        $before = $this->container->getDefinitions();
        $loader = new PhpFileLoader($this->container, new FileLocator($directory));
        $loader->registerClasses($prototype, $namespace, rtrim($directory, '/').'/', $exclude);

        foreach ($before as $id => $definition) {
            if (!$this->container->hasDefinition($id) || $this->container->getDefinition($id) === $definition) {
                continue;
            }

            /** @var array<string, list<array<string, mixed>>> $tags */
            $tags = $prototype->getTags();

            foreach ($tags as $name => $instances) {
                foreach ($definition->hasTag($name) ? [] : $instances as $attributes) {
                    $definition->addTag($name, $attributes);
                }
            }

            if ($prototype->isPublic()) {
                $definition->setPublic(true);
            }

            $this->container->setDefinition($id, $definition);
        }
    }

    /**
     * Adds configuration for another bundle, e.g. `prependConfig('twig', ['globals' => [...]])`.
     *
     * @param array<string, mixed> $config
     */
    public function prependConfig(string $bundleAlias, array $config): void
    {
        $this->container->prependExtensionConfig($bundleAlias, $config);
    }

    /**
     * Appends an entry to a list parameter shared by all extensions, e.g. the routes they register.
     *
     * @internal Used by Quire's own extenders
     */
    public function appendToParameter(string $name, mixed $value): void
    {
        $current = $this->container->hasParameter($name) ? $this->container->getParameter($name) : [];
        $list = \is_array($current) ? array_values($current) : [];
        $list[] = $value;

        $this->container->setParameter($name, $list);
    }

    /**
     * Creates an exception whose message names this extension and the extender method.
     */
    public function error(string $extender, string $message): ExtenderException
    {
        return new ExtenderException(\sprintf('[%s] %s: %s', $this->id, $extender, $message));
    }
}
