<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

use Quire\Runtime\SiteWarningsInterface;

/**
 * An opt-in box whose action no enabled extension provides isn't offered: the site report says so.
 *
 * @internal
 */
final readonly class OptInWarnings implements SiteWarningsInterface
{
    public function __construct(
        private Forms $forms,
        private OptInActions $actions,
    ) {
    }

    public function warnings(): array
    {
        $warnings = [];

        foreach ($this->forms->all() as $form) {
            foreach ($form->fields as $field) {
                if (null !== $field->optIn && !$this->actions->has($field->optIn)) {
                    $warnings[] = \sprintf('The form "%s" doesn\'t offer its opt-in "%s": no enabled extension provides "%s". Enable the extension that does, or remove the opt-in.', $form->name, $field->name(), $field->optIn);
                }
            }
        }

        return $warnings;
    }
}
