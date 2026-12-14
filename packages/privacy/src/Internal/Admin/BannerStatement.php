<?php

declare(strict_types=1);

namespace Quire\Privacy\Internal\Admin;

use Quire\Admin\Site\SiteStatement;
use Quire\Admin\Site\SiteStatementsInterface;
use Quire\Privacy\Internal\Theme\Banner;
use Quire\Privacy\Services;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Whether visitors are asked about cookies.
 *
 * @internal
 */
final readonly class BannerStatement implements SiteStatementsInterface
{
    public function __construct(
        private Banner $banner,
        private Services $services,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {
    }

    public function statements(): iterable
    {
        if (!$this->banner->shown()) {
            yield new SiteStatement('quire-privacy.banner', SiteStatement::OK, $this->translator->trans('Visitors see **no cookie banner**: nothing on the site needs their consent.', [], 'quire-privacy'));

            return;
        }

        yield new SiteStatement('quire-privacy.banner', SiteStatement::OK, $this->translator->trans('Visitors see **a cookie banner**: {count, plural, one {# service needs} other {# services need}} their consent.', ['count' => \count($this->services->askedAbout())], 'quire-privacy'), action: [
            'label' => $this->translator->trans('See it', [], 'quire-privacy'),
            'url' => $this->urls->generate(PrivacyController::ROUTE),
        ]);
    }
}
