<?php

declare(strict_types=1);

namespace Quire\Health\Check;

use Doctrine\DBAL\Connection;
use Quire\Extension\Boot\CompileTimeState;
use Quire\Health\HealthCheckInterface;
use Quire\Health\HealthStatus;
use Quire\Theme\Themes;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Checks that the content types made in the admin are built. A pinned build is made without the
 * database, so without them: their items would have no type while the site runs pinned.
 */
final readonly class SchemaCheck implements HealthCheckInterface
{
    public function __construct(
        private Connection $connection,
        #[Autowire(param: Themes::PINNED_PARAMETER)]
        private bool $pinned,
    ) {
    }

    public function name(): string
    {
        return 'schema';
    }

    public function check(): HealthStatus
    {
        if (!$this->pinned) {
            return HealthStatus::healthy();
        }

        try {
            [, $documents] = CompileTimeState::schemaHeadIn($this->connection);
        } catch (\Throwable $e) {
            return HealthStatus::unhealthy($e::class);
        }

        return [] === $documents ? HealthStatus::healthy() : HealthStatus::unhealthy(\sprintf(
            1 === \count($documents)
                ? 'The site is pinned ("quire.extensions.pinned"), so the content type made in the admin isn\'t built. Stop pinning, or move it into the site\'s code.'
                : 'The site is pinned ("quire.extensions.pinned"), so the %d content types made in the admin aren\'t built. Stop pinning, or move them into the site\'s code.',
            \count($documents),
        ));
    }
}
