<?php

declare(strict_types=1);

namespace Quire\PersonalData\Internal;

use Quire\PersonalData\Job\PrunePersonalDataRequests;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @internal
 */
#[AsMessageHandler]
final readonly class PrunePersonalDataRequestsHandler
{
    public function __construct(
        private PersonalDataDelivery $delivery,
    ) {
    }

    public function __invoke(PrunePersonalDataRequests $job): void
    {
        $this->delivery->prune();
    }
}
