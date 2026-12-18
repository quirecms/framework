<?php

declare(strict_types=1);

namespace Quire\Theme\Navigation;

use Quire\Extend\Routes;
use Quire\Routing\ExtensionRouteLoader;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Seeing the site with the menus' drafts before they're published, only for the person who looks: until
 * they stop, each menu shows its draft (or what's published, where it has none), and everyone else sees
 * the site as it is. It takes the ability to change the menus, checked again on every page, so whoever
 * loses it stops seeing drafts at once.
 *
 * @api
 */
final readonly class NavigationPreview
{
    public const string ABILITY = 'quire.navigation.manage';

    private const string SESSION_KEY = '_quire_navigation_preview';

    public function __construct(
        private RequestStack $requests,
        private Security $security,
    ) {
    }

    /**
     * @throws \LogicException when the person may not
     */
    public function start(): void
    {
        if (!$this->security->isGranted(self::ABILITY)) {
            throw new \LogicException('Previewing menus takes the ability "'.self::ABILITY.'".');
        }

        $this->requests->getSession()->set(self::SESSION_KEY, true);
    }

    public function stop(): void
    {
        $this->requests->getSession()->remove(self::SESSION_KEY);
    }

    /**
     * Whether this request shows the drafts: a page of the site, not of the admin, where the menus are
     * edited against what visitors see.
     */
    public function active(): bool
    {
        $request = $this->requests->getMainRequest();

        return $request instanceof Request
            && Routes::ADMIN !== $request->attributes->get(ExtensionRouteLoader::GROUP)
            && $request->hasPreviousSession() && true === $request->getSession()->get(self::SESSION_KEY) && $this->security->isGranted(self::ABILITY);
    }
}
