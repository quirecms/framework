<?php

declare(strict_types=1);

namespace Quire\Forms;

/**
 * What an opt-in action adds to a form's own mail to the visitor, e.g. a "confirm your subscription"
 * button: an HTML part (already escaped) and a text part.
 *
 * @api
 *
 * @experimental With {@see OptInActionInterface}
 */
final readonly class MailBlock
{
    public function __construct(
        public string $html,
        public string $text,
    ) {
    }
}
