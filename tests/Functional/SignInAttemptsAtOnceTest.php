<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Sign-in attempts for one account that are handled at the same time each count towards its limit (5 a
 * minute from one address), as they would one after another.
 */
final class SignInAttemptsAtOnceTest extends TestCase
{
    private const int ATTEMPTS = 10;

    public function testAttemptsAtTheSameTimeAreCountedEach(): void
    {
        // An account and an address of their own: the limits' counts outlive a run, and the address's own
        // limit (25 a minute) would refuse a run soon after another
        $username = 'at-once-'.bin2hex(random_bytes(6));
        $address = '10.'.random_int(0, 255).'.'.random_int(0, 255).'.'.random_int(1, 254);
        // Late enough for every process to have booted its kernel, from a warm cache (as the tests run)
        $startAt = \sprintf('%.6F', microtime(true) + 8);

        $processes = [];
        for ($i = 0; $i < self::ATTEMPTS; ++$i) {
            $processes[] = $process = new Process([\PHP_BINARY, __DIR__.'/../Support/sign-in-attempt.php', $username, $address, $startAt], \dirname(__DIR__, 2), ['APP_ENV' => 'test']);
            $process->setTimeout(60);
            $process->start();
        }

        $allowed = 0;
        foreach ($processes as $process) {
            $process->wait();
            self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $allowed += (int) trim($process->getOutput());
        }

        self::assertSame(5, $allowed, 'Of 10 attempts at once, the first 5 go on to the password check and the rest are refused.');
    }
}
