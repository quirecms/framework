<?php

declare(strict_types=1);

namespace Quire\Fixtures\Pages;

use Quire\PublicUrl\PublicUrl;
use Quire\PublicUrl\PublicUrlProviderInterface;

/**
 * Its own pages, with paths that aren't valid among them, and as many more as a test asks for.
 */
final class PageUrls implements PublicUrlProviderInterface
{
    /** How many generated pages it lists besides its own */
    public static int $more = 0;

    /** How often it was asked */
    public static int $asked = 0;

    public function urls(): iterable
    {
        ++self::$asked;

        yield new PublicUrl('/fixture/about', new \DateTimeImmutable('2026-01-02 03:04:05 UTC'));
        yield new PublicUrl('//evil.test/x');
        yield new PublicUrl('/fixture/<loc>');
        yield new PublicUrl('/fixture/été');
        yield new PublicUrl('/fixture/search?q=x');
        yield new PublicUrl('/fixture/a&b');

        for ($i = 1; $i <= self::$more; ++$i) {
            yield new PublicUrl('/fixture/'.$i);
        }
    }
}
