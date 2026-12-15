<?php

declare(strict_types=1);

namespace Quire\Content\Permalink\Internal;

use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Permalink\Permalinks;
use Quire\Content\Type\Capability;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Settings\Settings;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\RouterInterface;

/**
 * Decides what the homepage shows: the site serves it, and the admin says when it can't.
 *
 * @internal
 */
final readonly class Homepage
{
    public function __construct(
        private Permalinks $permalinks,
        private ContentRepository $content,
        private ContentTypeRegistry $types,
        private Settings $settings,
        private RouterInterface $router,
    ) {
    }

    public function target(): HomepageTarget
    {
        return match ($this->permalinks->homepage()) {
            'page' => $this->page(),
            'route' => $this->route(),
            'edition' => $this->edition(),
            default => $this->listing(),
        };
    }

    private function listing(): HomepageTarget
    {
        $type = $this->settings->getString('site.homepage_listing');

        return $this->hasList($type)
            ? new HomepageTarget('listing', type: $type)
            : new HomepageTarget('listing', HomepageTarget::NO_LIST, \sprintf('The homepage should list "%s", which isn\'t a content type with a list.', $type));
    }

    private function edition(): HomepageTarget
    {
        $type = $this->settings->getString('site.homepage_listing');

        return match (true) {
            !$this->hasList($type) => new HomepageTarget('edition', HomepageTarget::NO_LIST, \sprintf('The homepage should be an edition of "%s", which isn\'t a content type with a list.', $type)),
            null === $this->permalinks->configuredListingPath($type) => new HomepageTarget('edition', HomepageTarget::NO_ADDRESS, \sprintf('The homepage should be an edition of "%1$s", whose list has no address of its own: set one with "%2$s%1$s", e.g. /blog.', $type, PermalinkSettings::LISTING_PREFIX)),
            default => new HomepageTarget('edition', type: $type),
        };
    }

    private function page(): HomepageTarget
    {
        $id = $this->permalinks->homepageId();
        $page = null === $id ? null : $this->content->query('page')->where('id', '=', $id)->first();

        return $page instanceof Content
            ? new HomepageTarget('page', page: $page)
            : new HomepageTarget('page', HomepageTarget::NO_PAGE, 'The homepage should show a page that doesn\'t exist or isn\'t published.');
    }

    private function route(): HomepageTarget
    {
        $name = $this->settings->get('site.homepage_route');

        try {
            /** @var array<string, mixed>|null $attributes */
            $attributes = \is_string($name) ? $this->router->match($this->router->generate($name)) : null;
        } catch (RoutingException $e) {
            return new HomepageTarget('route', HomepageTarget::NO_ROUTE, \sprintf('The homepage should show the route "%s": %s', $name, $e->getMessage()));
        }

        return null === $attributes || \in_array($attributes['_route'] ?? null, [Permalinks::HOME_ROUTE, Permalinks::CONTENT_ROUTE], true)
            ? new HomepageTarget('route', HomepageTarget::NO_ROUTE, 'The homepage should show a route, but none is set.')
            : new HomepageTarget('route', route: $attributes);
    }

    private function hasList(string $type): bool
    {
        return $this->types->has($type) && $this->types->get($type)->has(Capability::LISTABLE);
    }
}
