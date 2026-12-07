<?php

declare(strict_types=1);

namespace Quire\Forms;

/**
 * The forms' settings.
 *
 * @experimental until the form builder has shipped once
 */
final class FormsSettings
{
    /** Where submissions are mailed, one address per line; empty: to the site's admins. A form may name its own. */
    public const string NOTIFY_TO = 'quire-forms.notify_to';

    private function __construct()
    {
    }
}
