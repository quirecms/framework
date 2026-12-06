<?php

declare(strict_types=1);

namespace Quire\Tests\Extend;

use Quire\Extend\PublicUrls;
use Quire\PublicUrl\PublicUrl;
use Quire\PublicUrl\PublicUrlProviderInterface;

final class PublicUrlsTest extends ExtenderTestCase
{
    public function testExtensionsAddProviders(): void
    {
        $this->apply(new PublicUrls()->provider('reviews', ReviewUrls::class)->provider('review-feeds', FeedUrls::class));

        self::assertSame([
            ['key' => 'reviews', 'class' => ReviewUrls::class, 'owner' => 'acme-reviews'],
            ['key' => 'review-feeds', 'class' => FeedUrls::class, 'owner' => 'acme-reviews'],
        ], $this->parameter(PublicUrls::PARAMETER));
        self::assertTrue($this->container->getDefinition(ReviewUrls::class)->hasTag(PublicUrls::TAG));
    }

    /**
     * A key names a file of the sitemap, so it's as strict as an extension's ID; Quire's own are taken.
     */
    public function testKeysAndClasses(): void
    {
        foreach (['', 'Reviews', 'reviews_all', '-reviews', 'reviews-', 'reviews--all', 'reviews/1', 'reviews.xml', str_repeat('a', 65)] as $key) {
            $this->assertExtenderFails(new PublicUrls()->provider($key, ReviewUrls::class), 'A key is lowercase letters, digits and single hyphens');
        }

        foreach (['home', 'content-reviews', 'list-reviews'] as $key) {
            $this->assertExtenderFails(new PublicUrls()->provider($key, ReviewUrls::class), 'are Quire\'s own');
        }

        // @phpstan-ignore argument.type (testing the runtime check)
        $this->assertExtenderFails(new PublicUrls()->provider('reviews', \stdClass::class), 'Providers are classes implementing Quire\PublicUrl\PublicUrlProviderInterface.');

        $this->apply(new PublicUrls()->provider('reviews', ReviewUrls::class));
        $this->assertExtenderFails(new PublicUrls()->provider('reviews', FeedUrls::class), 'The key is already used by "acme-reviews".');
    }
}

final class ReviewUrls implements PublicUrlProviderInterface
{
    public function urls(): iterable
    {
        yield new PublicUrl('/reviews');
    }
}

final class FeedUrls implements PublicUrlProviderInterface
{
    public function urls(): iterable
    {
        return [];
    }
}
