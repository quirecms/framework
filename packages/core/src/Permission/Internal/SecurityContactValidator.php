<?php

declare(strict_types=1);

namespace Quire\Permission\Internal;

use Quire\Permission\StrictGrants;
use Quire\Settings\Settings;
use Quire\Settings\SettingValidatorInterface;

/**
 * Accepts only one email address as whom to tell about protected permissions.
 *
 * @internal
 */
final readonly class SecurityContactValidator implements SettingValidatorInterface
{
    public function validate(string $key, mixed $value, Settings $settings): ?string
    {
        return StrictGrants::CONTACT !== $key || null === $value || false !== filter_var($value, \FILTER_VALIDATE_EMAIL)
            ? null
            : 'Use one email address, e.g. "security@example.com".';
    }
}
