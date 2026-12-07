<?php

declare(strict_types=1);

namespace Quire\Runtime;

/**
 * Adds an extension's warnings to the site report (`bin/console quire:about`, the admin's Setup page):
 * something set up so that what the extension offers can't work, said with how to fix it. Tagged
 * automatically.
 *
 * Warnings never fail the report: a check that can't run says so as a warning, and never throws.
 *
 * @api
 *
 * @experimental Until a second extension besides quire/forms reports warnings
 */
interface SiteWarningsInterface
{
    public const string TAG = 'quire.site_warnings';

    /**
     * @return list<string> Each warning in a sentence or two, saying what to do
     */
    public function warnings(): array;
}
