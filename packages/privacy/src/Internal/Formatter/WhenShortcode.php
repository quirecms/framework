<?php

declare(strict_types=1);

namespace Quire\Privacy\Internal\Formatter;

use Quire\Formatter\FormatContext;
use Quire\Formatter\Shortcode;
use Quire\Formatter\ShortcodeInterface;
use Quire\Privacy\Service;
use Quire\Privacy\Services;

/**
 * [[privacy_when service="<id>"]]…[[/privacy_when]] in a page's text: the part of a privacy notice that
 * holds only while a service runs, e.g. what Google Analytics collects; with "off", the part that holds
 * only while it doesn't ("This site sets no cookies."). Decided when the page is shown, from the
 * services as they are then, so the notice follows the owner's settings without being edited.
 *
 * A service the site doesn't declare, or no service at all, is shown as written: a misspelled ID must not
 * hide or show a part of the notice without anyone noticing.
 *
 * @internal
 */
final readonly class WhenShortcode implements ShortcodeInterface
{
    public function __construct(private Services $services)
    {
    }

    public function render(Shortcode $shortcode, FormatContext $context): string
    {
        $id = $shortcode->attribute('service');
        $declared = array_map(static fn (Service $service): string => $service->id, $this->services->declared());

        if (null === $id || !\in_array($id, $declared, true)) {
            return '<p>'.htmlspecialchars($shortcode->source, \ENT_QUOTES | \ENT_SUBSTITUTE).'</p>';
        }

        $runs = $this->services->get($id) instanceof Service;

        return $runs !== $shortcode->has('off') ? $context->renderBody($shortcode) : '';
    }
}
