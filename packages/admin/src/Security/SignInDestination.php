<?php

declare(strict_types=1);

namespace Quire\Admin\Security;

use Quire\Content\Permalink\Permalinks;
use Quire\Routing\AdminAccessListener;
use Quire\Routing\ExtensionRouteLoader;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Where signing in leads those who may use the admin: to the page that asked them to sign in, otherwise to
 * the admin instead of the site's home page. Only the home page is replaced, so a firewall whose
 * "default_target_path" is another page keeps it, and only on Quire's own routes.
 *
 * @internal
 */
final readonly class SignInDestination
{
    use TargetPathTrait;

    /** On the request: whether a page was asked for, the home page included */
    private const string ASKED = '_quire_admin_sign_in_asked';

    public function __construct(
        private RequestStack $requests,
        private Security $security,
        private Permalinks $permalinks,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * Before the authenticator makes its redirect: it takes the page out of the session, and a redirect to a
     * members-only home page looks the same as one to nowhere in particular.
     */
    #[AsEventListener(event: CheckPassportEvent::class)]
    public function remember(): void
    {
        $request = $this->requests->getCurrentRequest();

        // Symfony calls this for every firewall: an application's own, e.g. of a stateless API, keeps its session unread
        if (!$request instanceof Request || !$request->attributes->getBoolean(ExtensionRouteLoader::QUIRE_ROUTE)) {
            return;
        }

        $firewall = $this->security->getFirewallConfig($request)?->getName();

        if (null === $firewall) {
            return;
        }

        $asked = '' !== $request->request->getString('_target_path')
            || ($request->hasSession() && null !== $this->getTargetPath($request->getSession(), $firewall));
        $request->attributes->set(self::ASKED, $asked);
    }

    /**
     * After core's listener, which keeps the redirect on the site.
     */
    #[AsEventListener(priority: -64)]
    public function lead(LoginSuccessEvent $event): void
    {
        $response = $event->getResponse();
        $request = $event->getRequest();

        if (!$response instanceof RedirectResponse || !$request->attributes->getBoolean(ExtensionRouteLoader::QUIRE_ROUTE) || $request->attributes->getBoolean(self::ASKED)) {
            return;
        }

        // On the host they sign in on: a site can have several, and Permalinks' absolute URL names the main one
        $home = $this->permalinks->homeUrl();
        $homes = [$home, $request->getSchemeAndHttpHost().$home];

        if (\in_array($response->getTargetUrl(), $homes, true) && $this->security->isGrantedForUser($event->getUser(), AdminAccessListener::ABILITY)) {
            $response->setTargetUrl($this->urls->generate('quire_admin_dashboard'));
        }
    }
}
