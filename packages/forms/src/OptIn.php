<?php

declare(strict_types=1);

namespace Quire\Forms;

/**
 * A visitor ticked a form's opt-in box (see {@see Extend\Form::optIn()}), e.g. "Also send me the newsletter".
 *
 * @api
 *
 * @experimental With {@see OptInActionInterface}
 */
final readonly class OptIn
{
    public function __construct(
        /** The form's subject: the address the visitor typed, lowercased. Nobody has confirmed it's theirs. */
        public string $email,
        public string $form,
        public string $submissionId,
        /** The version of the form the visitor saw: its wording, the record of what they agreed to */
        public string $versionId,
        /** The opt-in field's name */
        public string $field,
        /** The form mails the address itself (e.g. a download link): add to that mail with mailBlock() rather than mail it again */
        public bool $mailedByForm,
    ) {
    }
}
