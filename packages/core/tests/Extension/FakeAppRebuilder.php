<?php

declare(strict_types=1);

namespace Quire\Tests\Extension;

use Quire\Extension\Rebuild\AppRebuilderInterface;
use Quire\Extension\Rebuild\RebuildFailedException;

/**
 * Records rebuilds instead of running console commands; can be told to fail the next ones.
 */
final class FakeAppRebuilder implements AppRebuilderInterface
{
    /** @var list<string> "migrate" or "no-migrate", one per call */
    public array $calls = [];

    /** How many of the next rebuilds fail */
    public int $failNext = 0;

    public function rebuild(bool $migrate, \Closure $output): void
    {
        $this->calls[] = $migrate ? 'migrate' : 'no-migrate';

        if ($this->failNext > 0) {
            --$this->failNext;

            throw new RebuildFailedException('"bin/console quire:migrations:migrate" failed with exit code 1.');
        }
    }
}
