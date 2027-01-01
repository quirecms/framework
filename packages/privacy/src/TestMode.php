<?php

declare(strict_types=1);

namespace Quire\Privacy;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Whether this is a test site, where nothing is sent to the services visitors are asked about.
 *
 * @api
 */
final readonly class TestMode
{
    public function __construct(
        private PrivacySettings $settings,
        private RequestStack $requests,
        #[Autowire(param: 'kernel.environment')]
        private string $environment,
        #[Autowire(param: 'router.request_context.base_url')]
        private string $siteUri = '',
    ) {
    }

    /**
     * Whether nothing is sent: outside production, or on a host other than the site's own address
     * (a temporary domain, a preview), unless the owner turned that off. Visitors are still asked, and
     * told. A site served on two hosts without a redirect (apex and www) sends nothing on the other.
     */
    public function isOn(): bool
    {
        if ($this->settings->sendInTest()) {
            return false;
        }

        if ('prod' !== $this->environment) {
            return true;
        }

        $site = parse_url($this->siteUri, \PHP_URL_HOST);
        $request = $this->requests->getMainRequest();

        if (!\is_string($site) || '' === $site || 'localhost' === $site || !$request instanceof Request) {
            return false;
        }

        return strtolower($request->getHost()) !== strtolower($site);
    }
}
