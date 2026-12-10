<?php

declare(strict_types=1);

namespace Quire\Privacy\Tests\Fixtures;

use Quire\Privacy\ServiceSwitchInterface;

/**
 * The switch of the test service "acme-stats", turned on or off as an owner would in the settings.
 */
final class ToggledSwitch implements ServiceSwitchInterface
{
    public function __construct(public bool $enabled)
    {
    }

    public static function service(): string
    {
        return 'acme-stats';
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function config(): array
    {
        return [];
    }
}
