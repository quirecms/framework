<?php

declare(strict_types=1);

namespace Quire\Fixtures\Hello\Formatter;

use Quire\Formatter\FormatContext;
use Quire\Formatter\Shortcode;
use Quire\Formatter\ShortcodeInterface;

/**
 * A box around its body: `[[box]]…[[/box]]`.
 */
final class BoxShortcode implements ShortcodeInterface
{
    public function render(Shortcode $shortcode, FormatContext $context): string
    {
        return \sprintf('<aside class="hello-box" data-depth="%d">%s</aside>', $context->depth, $context->renderBody($shortcode));
    }
}
