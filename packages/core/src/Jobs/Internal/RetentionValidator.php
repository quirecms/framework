<?php

declare(strict_types=1);

namespace Quire\Jobs\Internal;

use Quire\Jobs\PruneFailedJobs;
use Quire\Settings\Settings;
use Quire\Settings\SettingValidatorInterface;

/**
 * Keeps failed jobs for at least a day: long enough to see why they failed, and retry them.
 *
 * @internal
 */
final readonly class RetentionValidator implements SettingValidatorInterface
{
    public function validate(string $key, mixed $value, Settings $settings): ?string
    {
        if (PruneFailedJobs::RETENTION_SETTING !== $key || (\is_int($value) && $value >= 1)) {
            return null;
        }

        return 'Keep them for at least 1 day.';
    }
}
