<?php

declare(strict_types=1);

namespace Quire\Theme\Internal;

use Quire\Extend\Assets;
use Quire\Extension\InstalledExtensions;
use Quire\Theme\Themes;
use Symfony\Component\AssetMapper\ImportMap\Resolver\JsDelivrEsmResolver;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;

/**
 * Makes AssetMapper read the importmap through {@see ImportMapConfigReader}, which adds the scripts of
 * Extend\Assets as entrypoints, and the npm packages of extensions and themes. Those that Quire ships come
 * from {@see ShippedPackages}; the download of any other is tried again when its host fails.
 *
 * @internal
 */
final class AssetsPass implements CompilerPassInterface
{
    public const string CONFIG_READER = 'asset_mapper.importmap.config_reader';

    private const string RESOLVER = 'asset_mapper.importmap.resolver';

    /** A host that doesn't answer (0) or fails; never an answer such as "not found" */
    private const array RETRIED = [0, 500, 502, 503, 504];

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::CONFIG_READER)) {
            return;
        }

        $container->getDefinition(self::CONFIG_READER)
            ->setClass(ImportMapConfigReader::class)
            ->addArgument(new Parameter(Assets::PARAMETER))
            ->addArgument(new Parameter(Themes::CHAIN_PARAMETER))
            ->addArgument(new Parameter(Assets::PACKAGES_PARAMETER));

        if (!$container->hasDefinition(self::RESOLVER)) {
            return;
        }

        $resolver = $container->getDefinition(self::RESOLVER);

        // Twice more, after 1 s and 2 s
        if (JsDelivrEsmResolver::class === $resolver->getClass()) {
            $resolver->setArgument(0, new Definition(RetryableHttpClient::class, [
                $resolver->getArgument(0),
                new Definition(GenericRetryStrategy::class, [self::RETRIED]),
                2,
            ]));
        }

        $container->register(ShippedPackages::class, ShippedPackages::class)
            ->setDecoratedService(self::RESOLVER)
            ->setArguments([new Reference(ShippedPackages::class.'.inner'), new Reference(InstalledExtensions::class)]);
    }
}
