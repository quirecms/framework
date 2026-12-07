<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Delivery;

use Quire\Forms\Internal\Forms;
use Quire\Runtime\SiteWarningsInterface;

/**
 * A form that delivers a file with nowhere for replies to go is never shown: the site report says why.
 *
 * @internal
 */
final readonly class DeliveryWarnings implements SiteWarningsInterface
{
    public function __construct(
        private Forms $forms,
        private ReplyTo $replyTo,
    ) {
    }

    public function warnings(): array
    {
        $warnings = [];

        foreach ($this->forms->all() as $form) {
            if (null !== $form->delivers && null === $this->replyTo->address($form->notify)) {
                $warnings[] = \sprintf('The form "%s" delivers a file, but isn\'t shown: its emails tell people to reply to have their address removed, and replies have nowhere to go. Set "Send submissions to" in the admin\'s form settings, or give the form an address with notify().', $form->name);
            }
        }

        return $warnings;
    }
}
