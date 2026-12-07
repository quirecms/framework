<?php

declare(strict_types=1);

namespace Quire\Fixtures\Forms;

use Quire\Forms\MailBlock;
use Quire\Forms\OptIn;
use Quire\Forms\OptInActionInterface;

/**
 * An opt-in action for forms' tests: it records what it's given, adds a block to a form's own mail, and
 * fails for addresses that start with "fail".
 */
final class RecordingOptIn implements OptInActionInterface
{
    /** @var list<OptIn> */
    public static array $optIns = [];

    public function id(): string
    {
        return 'quire-fixture-forms.record';
    }

    public function optIn(OptIn $optIn): void
    {
        if (str_starts_with($optIn->email, 'fail')) {
            throw new \RuntimeException('The opt-in failed.');
        }

        self::$optIns[] = $optIn;
    }

    public function mailBlock(OptIn $optIn): MailBlock
    {
        return new MailBlock('<p class="opt-in">Confirm the newsletter</p>', 'Confirm the newsletter');
    }
}
