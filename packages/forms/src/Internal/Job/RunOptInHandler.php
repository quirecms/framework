<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Job;

use Quire\Forms\Internal\OptInActions;
use Quire\Forms\Internal\Submissions;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Hands a ticked opt-in to its action; one that fails is logged, and the submission stays.
 *
 * @internal
 */
#[AsMessageHandler]
final readonly class RunOptInHandler
{
    public function __construct(
        private Submissions $submissions,
        private OptInActions $actions,
    ) {
    }

    public function __invoke(RunOptIn $job): void
    {
        $submission = $this->submissions->find($job->submissionId);
        $version = $this->submissions->versionOf($job->submissionId);

        if (null === $submission || null === $version) {
            return; // deleted meanwhile
        }

        foreach (OptInActions::ticked($submission, $version, false) as ['action' => $action, 'optIn' => $optIn]) {
            if ($optIn->field === $job->field) {
                $this->actions->optIn($action, $optIn);
            }
        }
    }
}
