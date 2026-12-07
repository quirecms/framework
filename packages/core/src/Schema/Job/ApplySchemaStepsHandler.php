<?php

declare(strict_types=1);

namespace Quire\Schema\Job;

use Quire\Schema\Internal\SchemaStepRunner;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @internal
 */
#[AsMessageHandler]
final readonly class ApplySchemaStepsHandler
{
    public function __construct(
        private SchemaStepRunner $runner,
    ) {
    }

    public function __invoke(ApplySchemaSteps $job): void
    {
        $this->runner->run(static function (string $progress): void {
        });
    }
}
