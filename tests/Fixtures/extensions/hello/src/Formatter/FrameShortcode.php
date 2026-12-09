<?php

declare(strict_types=1);

namespace Quire\Fixtures\Hello\Formatter;

use Quire\Formatter\FormatContext;
use Quire\Formatter\Shortcode;
use Quire\Formatter\ShortcodeInterface;

/**
 * A trusted frame around its body: `[[frame]]…[[/frame]]`. Its own output isn't sanitized, so the body
 * goes through renderBody() only.
 */
final class FrameShortcode implements ShortcodeInterface
{
    public function render(Shortcode $shortcode, FormatContext $context): string
    {
        return '<figure class="hello-frame">'.$context->renderBody($shortcode).'</figure>';
    }
}
