<?php

declare(strict_types=1);

namespace Quire\Seo\Internal;

use Quire\Content\Event\ContentDeleted;
use Quire\Content\Event\ContentPublished;
use Quire\Content\Event\ContentPurged;
use Quire\Content\Event\ContentRestored;
use Quire\Content\Event\ContentUnpublished;
use Quire\Content\Event\ContentUpdated;
use Quire\Settings\Event\SettingChanged;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * The sitemap is made again as soon as what it lists may have changed: content, or a setting (the
 * permalinks, the homepage, who may view a type).
 *
 * @internal
 */
final readonly class ForgetSitemap
{
    public function __construct(
        private Sitemap $sitemap,
    ) {
    }

    #[AsEventListener(ContentPublished::class)]
    #[AsEventListener(ContentUnpublished::class)]
    #[AsEventListener(ContentUpdated::class)]
    #[AsEventListener(ContentDeleted::class)]
    #[AsEventListener(ContentRestored::class)]
    #[AsEventListener(ContentPurged::class)]
    #[AsEventListener(SettingChanged::class)]
    public function __invoke(): void
    {
        $this->sitemap->forget();
    }
}
