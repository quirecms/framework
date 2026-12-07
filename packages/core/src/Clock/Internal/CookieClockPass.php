<?php

declare(strict_types=1);

namespace Quire\Clock\Internal;

use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * "Keep me signed in" cookies expire by the system's time, not the site's clock: the browser that keeps
 * them reads the system's. Symfony takes the "clock" service for them, which a development
 * site moves to another date ({@see ShiftedClock}): its cookies would expire before they're set.
 *
 * @internal
 */
final class CookieClockPass implements CompilerPassInterface
{
    /** Symfony's services, and the position of their clock argument */
    private const array SERVICES = [
        'security.authenticator.remember_me_signature_hasher' => 5,
        'security.authenticator.signature_remember_me_handler' => 5,
    ];

    public function process(ContainerBuilder $container): void
    {
        foreach (self::SERVICES as $id => $index) {
            if ($container->hasDefinition($id)) {
                $container->getDefinition($id)->replaceArgument($index, new Definition(NativeClock::class));
            }
        }
    }
}
