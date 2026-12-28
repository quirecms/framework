<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Kernel;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\StorageInterface;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * One sign-in attempt as the firewall "main" counts it, made at a given moment, so that several processes
 * make theirs at the same time (sign-in-attempt.php).
 */
final class SignInAttempt
{
    /**
     * Whether the attempt may go on to the password check, rather than being refused by sign-in throttling.
     */
    public static function make(string $username, string $address, float $at): bool
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        // @phpstan-ignore symfonyContainer.serviceNotFound (the test container, which the test environment enables)
        $container = $kernel->getContainer()->get('test.service_container');
        \assert($container instanceof ContainerInterface);

        // The limits keep their state as configured; each read of it takes a while, so all attempts read it
        // before any of them saves it, unless they take turns.
        foreach (['limiter._login_local_main', 'limiter._login_global_main'] as $id) {
            $factory = $container->get($id);
            \assert($factory instanceof RateLimiterFactory);
            $property = new \ReflectionProperty(RateLimiterFactory::class, 'storage');
            $storage = $property->getValue($factory);
            \assert($storage instanceof StorageInterface);
            $property->setValue($factory, new PausingStorage($storage, 200_000));
        }

        // @phpstan-ignore symfonyContainer.privateService (the test container gives private services)
        $limiter = $container->get('security.login_throttling.main.limiter');

        $request = Request::create('/login', 'POST', server: ['REMOTE_ADDR' => $address]);
        $request->attributes->set(SecurityRequestAttributes::LAST_USERNAME, $username);

        time_sleep_until($at);

        return $limiter->consume($request)->isAccepted();
    }
}
