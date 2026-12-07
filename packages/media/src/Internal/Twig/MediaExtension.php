<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * @internal
 */
final class MediaExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('quire_file', [MediaRuntime::class, 'file']),
        ];
    }
}
