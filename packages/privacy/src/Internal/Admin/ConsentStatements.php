<?php

declare(strict_types=1);

namespace Quire\Privacy\Internal\Admin;

use Quire\Admin\Site\SiteStatement;
use Quire\Admin\Site\SiteStatementsInterface;
use Quire\Privacy\Internal\Theme\Banner;
use Quire\Privacy\PrivacySettings;
use Quire\Privacy\Service;
use Quire\Privacy\Services;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * More of what visitors see, on the page "Privacy and cookies": what the banner asks about, and what's wrong with it.
 *
 * @internal
 */
final readonly class ConsentStatements implements SiteStatementsInterface
{
    public function __construct(
        private Banner $banner,
        private Services $services,
        private PrivacySettings $settings,
        private TranslatorInterface $translator,
    ) {
    }

    public function statements(): iterable
    {
        // Nothing is asked about, so nothing can be wrong with it
        if (!$this->banner->shown()) {
            return;
        }

        if ($this->banner->testMode()) {
            yield new SiteStatement('quire-privacy.test', SiteStatement::ATTENTION, $this->trans('**Test mode:** here, nothing is sent to the services, even after visitors accept.'), $this->trans('It runs outside production and on other domains than the site\'s own, unless "Send outside production too" is on.'));
        }

        if (null === $this->settings->privacyPage()) {
            yield new SiteStatement('quire-privacy.notice', SiteStatement::ATTENTION, $this->trans('**No privacy notice is linked**, so visitors can\'t read what happens with their data.'), $this->trans('Write one (a page, with [[privacy_services]] listing the services) and set it in the settings.'));
        }

        $services = [];

        // By kind, as the banner has them
        foreach ($this->services->categories() as $category) {
            foreach (array_filter($this->services->askedAbout(), static fn (Service $service): bool => $category === $service->category) as $service) {
                $services[] = $service->label.' ('.$this->trans($category->label()).')';
            }
        }

        yield new SiteStatement('quire-privacy.asked', SiteStatement::OK, $this->trans('The banner asks about **{services}**.', ['services' => implode(', ', $services)]), $this->trans('single' === $this->banner->mode() ? 'With one kind of service, the banner asks about it by name; visitors accept or reject it.' : 'With several kinds of service, visitors accept all, reject all, or choose.'));
    }

    /**
     * @param array<string, string> $parameters
     */
    private function trans(string $text, array $parameters = []): string
    {
        return $this->translator->trans($text, $parameters, 'quire-privacy');
    }
}
