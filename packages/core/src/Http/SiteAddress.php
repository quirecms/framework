<?php

declare(strict_types=1);

namespace Quire\Http;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

/**
 * The site's address, the one absolute URLs name, whatever host a visitor reached it by: the
 * configured one ("framework.router.default_uri", DEFAULT_URI; Quire Server sets the site's main
 * domain). The request's host isn't trusted for it: a visitor chooses it (the Host header), and a site
 * reached by another name (www, a server's own name) would otherwise name that one.
 *
 * Links in emails may also use the request's host when the application trusts only its own hosts
 * ("framework.trusted_hosts"): see {@see generateLink()}. What names the site's own host to search
 * engines (the sitemap, robots.txt, canonical URLs) uses only the configured address.
 *
 * @api
 */
final readonly class SiteAddress
{
    public function __construct(
        private RouterInterface $router,
        private RequestStack $requests,
        #[Autowire(param: 'router.request_context.base_url')]
        private string $configured = '',
    ) {
    }

    /**
     * The configured address without a trailing slash, e.g. "https://example.com" or "https://example.com/cms"
     * when Quire is mounted under a path; null when none is set.
     */
    public function configured(): ?string
    {
        $context = $this->configuredContext();

        return $context instanceof RequestContext ? $this->base($context) : null;
    }

    /**
     * Whether the request reached the site by its configured host (not by another name of it); false when
     * no address is set.
     */
    public function isConfiguredHost(Request $request): bool
    {
        $context = $this->configuredContext();

        return $context instanceof RequestContext && strtolower($context->getHost()) === strtolower($request->getHost());
    }

    /**
     * A route's absolute URL at the configured address, or at the request's address when none is set.
     *
     * @param array<string, mixed> $parameters
     */
    public function generate(string $route, array $parameters = []): string
    {
        $context = $this->configuredContext();

        return $context instanceof RequestContext
            ? $this->generateIn($context, $route, $parameters)
            : $this->router->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * A route's absolute URL for a link sent away from the site (an email): at the configured address, or
     * the request's when the application trusts only its own hosts.
     *
     * @param array<string, mixed> $parameters
     *
     * @throws \LogicException when neither is set
     */
    public function generateLink(string $route, array $parameters = []): string
    {
        $context = $this->linkContext() ?? throw new \LogicException('Emails link to the site, so set its address with "framework.router.default_uri" (DEFAULT_URI in .env), or trust only its hosts with "framework.trusted_hosts".');

        return $this->generateIn($context, $route, $parameters);
    }

    /**
     * Where links sent away from the site point: the configured address, else the request's when the
     * application trusts only its own hosts; null when neither.
     */
    private function linkContext(): ?RequestContext
    {
        $request = $this->requests->getMainRequest();

        return match (true) {
            ($context = $this->configuredContext()) instanceof RequestContext => $context,
            $request instanceof Request && [] !== Request::getTrustedHosts() => new RequestContext()->fromRequest($request),
            default => null,
        };
    }

    private function configuredContext(): ?RequestContext
    {
        if ('' === $this->configured) {
            return null;
        }

        $context = RequestContext::fromUri($this->configured);

        return '' === $context->getHost() ? null : $context;
    }

    private function base(RequestContext $context): string
    {
        $scheme = $context->getScheme();
        $port = 'https' === $scheme ? $context->getHttpsPort() : $context->getHttpPort();
        $default = 'https' === $scheme ? 443 : 80;

        return \sprintf('%s://%s%s%s', $scheme, $context->getHost(), $port === $default ? '' : ':'.$port, rtrim($context->getBaseUrl(), '/'));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function generateIn(RequestContext $context, string $route, array $parameters): string
    {
        $previous = $this->router->getContext();
        $this->router->setContext($context);

        try {
            return $this->router->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
        } finally {
            $this->router->setContext($previous);
        }
    }
}
