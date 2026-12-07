<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Delivery;

use Quire\Forms\FormsSettings;
use Quire\Settings\Settings;

/**
 * Where replies to a download mail go: its footer tells the recipient to reply to have their address
 * removed, so a form that delivers a file works only when there is somewhere for that reply to go.
 *
 * @internal
 */
final readonly class ReplyTo
{
    public function __construct(private Settings $settings)
    {
    }

    /**
     * The form's first address, else the first of the "Send submissions to" setting; null when neither.
     *
     * @param list<string> $notify The form's own addresses
     */
    public function address(array $notify): ?string
    {
        $parts = preg_split('/[\s,;]+/', $this->settings->getString(FormsSettings::NOTIFY_TO), flags: \PREG_SPLIT_NO_EMPTY);
        $valid = static fn (string $address): bool => false !== filter_var($address, \FILTER_VALIDATE_EMAIL);

        return array_first(array_filter($notify, $valid)) ?? array_first(array_filter(false === $parts ? [] : $parts, $valid)) ?? null;
    }
}
