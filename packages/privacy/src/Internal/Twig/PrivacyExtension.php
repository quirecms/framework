<?php

declare(strict_types=1);

namespace Quire\Privacy\Internal\Twig;

use Quire\Privacy\Internal\Theme\Banner;
use Quire\Privacy\Internal\Theme\ServicesList;
use Twig\Attribute\AsTwigFunction;
use Twig\Environment;

/**
 * quire_consent_settings(): the "Cookie settings" opener where the theme wants it; and
 * quire_privacy_services(): the site's services for its privacy notice.
 *
 * @internal
 */
final readonly class PrivacyExtension
{
    public function __construct(private Banner $banner, private ServicesList $services)
    {
    }

    /**
     * The site's services, for its privacy notice: who runs each, what for, what it keeps and where
     * data goes, from their declarations.
     */
    #[AsTwigFunction('quire_privacy_services', isSafe: ['html'])]
    public function services(): string
    {
        return $this->services->render();
    }

    /**
     * The opener, once per page; nothing on a site that asks visitors nothing. Hidden until the consent
     * loader runs, so it's never a dead button. With {state: false}, without the visitor's choice beside it.
     *
     * @param array<mixed> $options
     */
    #[AsTwigFunction('quire_consent_settings', needsEnvironment: true, isSafe: ['html'])]
    public function settings(Environment $twig, array $options = []): string
    {
        foreach ($options as $key => $value) {
            if ('state' !== $key) {
                throw new \InvalidArgumentException(\sprintf('Unknown option "%s" for quire_consent_settings(); allowed: "state".', $key));
            }

            if (!\is_bool($value)) {
                throw new \InvalidArgumentException('The option "state" of quire_consent_settings() must be true or false.');
            }
        }

        return $this->banner->takeOpener() ? $twig->render('@quire_privacy/opener.html.twig', ['state' => $options['state'] ?? true]) : '';
    }
}
