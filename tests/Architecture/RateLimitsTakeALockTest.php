<?php

declare(strict_types=1);

namespace Quire\Tests\Architecture;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Every rate limit Quire builds takes a lock while it updates its count, so requests handled at the same
 * time each count: a RateLimiterFactory gets the lock factory as its third argument.
 */
final class RateLimitsTakeALockTest extends TestCase
{
    public function testEveryRateLimiterFactoryGetsALock(): void
    {
        $root = \dirname(__DIR__, 2).'/';
        $found = 0;
        $without = [];

        foreach (new Finder()->files()->in($root.'packages/*/src')->name('*.php') as $file) {
            $tokens = \PhpToken::tokenize($file->getContents());

            foreach ($tokens as $i => $token) {
                if (!$token->is(\T_NEW) || !$this->namesTheFactory($tokens, $i)) {
                    continue;
                }

                ++$found;
                if ($this->arguments($tokens, $i) < 3) {
                    $without[] = substr($file->getPathname(), \strlen($root)).':'.$token->line;
                }
            }
        }

        self::assertGreaterThan(0, $found, 'The test finds the rate limits.');
        self::assertSame([], $without, 'These rate limits are built without a lock.');
    }

    /**
     * @param array<\PhpToken> $tokens
     */
    private function namesTheFactory(array $tokens, int $new): bool
    {
        $i = $new + 1;
        while (isset($tokens[$i]) && $tokens[$i]->isIgnorable()) {
            ++$i;
        }

        return isset($tokens[$i]) && \in_array(ltrim($tokens[$i]->text, '\\'), ['RateLimiterFactory', \Symfony\Component\RateLimiter\RateLimiterFactory::class], true);
    }

    /**
     * The number of arguments of the call that starts after the token $new.
     *
     * @param array<\PhpToken> $tokens
     */
    private function arguments(array $tokens, int $new): int
    {
        $depth = 0;
        $arguments = 0;

        for ($i = $new + 1; isset($tokens[$i]); ++$i) {
            $text = $tokens[$i]->text;
            if (\in_array($text, ['(', '[', '{'], true)) {
                if (0 === $depth++ && '(' === $text) {
                    $arguments = 1;
                }
            } elseif (\in_array($text, [')', ']', '}'], true)) {
                if (0 === --$depth) {
                    return $arguments;
                }
            } elseif (1 === $depth && ',' === $text) {
                ++$arguments;
            }
        }

        return $arguments;
    }
}
