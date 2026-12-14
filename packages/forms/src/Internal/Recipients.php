<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

use Quire\Forms\FormsSettings;
use Quire\Settings\Settings;
use Quire\User\Role;
use Quire\User\User;
use Quire\User\UserRepository;

/**
 * Who a form's submissions are mailed to: the form's own addresses, else the setting's, else the site's admins'.
 *
 * @internal
 */
final readonly class Recipients
{
    public function __construct(
        private Settings $settings,
        private UserRepository $users,
    ) {
    }

    /**
     * @param array<mixed> $own The form's own addresses
     *
     * @return list<string>
     */
    public function of(array $own): array
    {
        $own = array_values(array_filter($own, \is_string(...)));

        if ([] !== $own) {
            return $own;
        }

        $listed = $this->listed();

        return [] !== $listed ? $listed : $this->admins();
    }

    /**
     * The setting's addresses.
     *
     * @return list<string>
     */
    public function listed(): array
    {
        $parts = preg_split('/[\s,;]+/', $this->settings->getString(FormsSettings::NOTIFY_TO), flags: \PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter(false === $parts ? [] : $parts, static fn (string $address): bool => false !== filter_var($address, \FILTER_VALIDATE_EMAIL)));
    }

    /**
     * @return list<string>
     */
    private function admins(): array
    {
        return array_values(array_filter(array_map(static fn (User $user): ?string => $user->email, $this->users->all(Role::ADMIN)), \is_string(...)));
    }
}
