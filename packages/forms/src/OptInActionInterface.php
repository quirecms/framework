<?php

declare(strict_types=1);

namespace Quire\Forms;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * What a form's opt-in box does when ticked, provided by another extension, e.g. quire/newsletter's
 * "quire-newsletter.subscribe". Forms keeps the choice with the submission and calls the action; it keeps
 * nothing of the action's own.
 *
 * Both methods run in background jobs, after the submission is kept, never in the visitor's request: an
 * action that fails is logged and dropped, and never costs the submission or the form's own mail.
 *
 * @api
 *
 * @experimental Until a second extension besides quire/newsletter provides one
 */
#[AutoconfigureTag(self::TAG)]
interface OptInActionInterface
{
    public const string TAG = 'quire_forms.opt_in_action';

    /**
     * Its ID, starting with the extension's, e.g. "quire-newsletter.subscribe".
     */
    public function id(): string;

    /**
     * Acts on the choice. When the form mails the visitor itself ({@see OptIn::$mailedByForm}), it sends
     * nothing: {@see mailBlock()} adds to that mail instead.
     */
    public function optIn(OptIn $optIn): void;

    /**
     * What to add to the form's own mail to the visitor, called after {@see optIn()} in the job that sends
     * it, so a secret it links to is made when it's sent; null for nothing.
     */
    public function mailBlock(OptIn $optIn): ?MailBlock;
}
