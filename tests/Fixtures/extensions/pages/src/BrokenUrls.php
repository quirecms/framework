<?php

declare(strict_types=1);

namespace Quire\Fixtures\Pages;

use Quire\PublicUrl\PublicUrl;
use Quire\PublicUrl\PublicUrlProviderInterface;

/**
 * A provider that fails part way.
 */
final class BrokenUrls implements PublicUrlProviderInterface
{
    public function urls(): iterable
    {
        yield new PublicUrl('/fixture/broken');

        throw new \RuntimeException('The pages couldn\'t be read.');
    }
}
