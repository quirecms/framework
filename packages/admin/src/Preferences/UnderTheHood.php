<?php

declare(strict_types=1);

namespace Quire\Admin\Preferences;

use Quire\User\Preference\UserPreferences;

/**
 * "Developer details": whether the admin shows what's behind it, i.e. the console commands of actions, IDs,
 * packages and environment variables. Each person switches it, as their preference "quire-admin.hood"; until they
 * do, it's off, whoever they are.
 *
 * @api
 */
final readonly class UnderTheHood
{
    public function __construct(
        private UserPreferences $preferences,
    ) {
    }

    public function isOn(): bool
    {
        return true === $this->preferences->mine(AdminPreferences::HOOD);
    }
}
