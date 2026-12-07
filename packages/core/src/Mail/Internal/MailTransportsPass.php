<?php

declare(strict_types=1);

namespace Quire\Mail\Internal;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The DSNs of the mail transports the site actually uses (framework.mailer), for {@see Transports}: as
 * configured, with environment variables resolved when read, never shown. Adds the transport "bulk" for
 * bulk email (newsletters), from MAILER_BULK_DSN; "null://null" when it isn't set, so bulk email never
 * goes through the site's other transports. A site that names its own "bulk" transport keeps it.
 *
 * @internal
 */
final readonly class MailTransportsPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $container->setParameter(Transports::NO_BULK_PARAMETER, 'null://null');

        if (!$container->hasDefinition('mailer.transports')) {
            $container->setParameter(Transports::PARAMETER, []);
            $container->setParameter(Transports::BULK_PARAMETER, null);

            return;
        }

        $definition = $container->getDefinition('mailer.transports');
        $transports = $definition->getArgument(0);
        $transports = \is_array($transports) ? array_filter($transports, \is_string(...)) : [];
        $bulk = $transports[Transports::BULK] ?? \sprintf('%%env(default:%s:%s)%%', Transports::NO_BULK_PARAMETER, Transports::BULK_ENV);
        $main = $transports;
        unset($main[Transports::BULK]);

        // The first transport stays the default: bulk email asks for its own by name
        $definition->setArgument(0, [...$transports, Transports::BULK => $bulk]);
        $container->setParameter(Transports::PARAMETER, array_values($main));
        $container->setParameter(Transports::BULK_PARAMETER, $bulk);
    }
}
