<?php

declare(strict_types=1);

/*
 * One sign-in attempt for an account, made at a given moment (see SignInAttempt). Prints 1 when it may go on
 * to the password check, 0 when sign-in throttling refuses it.
 *
 * Usage: php tests/Support/sign-in-attempt.php <username> <address> <at, as a Unix time with microseconds>
 */

use App\Tests\Support\SignInAttempt;
use Symfony\Component\Dotenv\Dotenv;

require __DIR__.'/../../vendor/autoload.php';

new Dotenv()->bootEnv(__DIR__.'/../../.env');

/** @var list<string> $arguments */
$arguments = $_SERVER['argv'];
[, $username, $address, $at] = $arguments;

echo SignInAttempt::make($username, $address, (float) $at) ? '1' : '0';
