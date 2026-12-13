<?php

declare(strict_types=1);

namespace Quire\Admin\Security;

use Quire\Admin\Permission\ProtectedPermissions;
use Quire\Extend\Routes;
use Quire\Permission\Delegation;
use Quire\Permission\Exception\MissingAbilityException;
use Quire\Permission\Permissions;
use Quire\Routing\AdminAccessListener;
use Quire\Routing\ExtensionRouteLoader;
use Quire\Translation\Labels;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Twig\Environment;

/**
 * The admin's answer to a refusal (403): what it takes and who can give it, instead of the theme's "Something
 * went wrong". A request for JSON gets the same as JSON. Guests never get here: the firewall sends them to
 * sign in first.
 *
 * @internal
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: -64)] // After the firewall's (1), before the error page's (-128)
final readonly class RefusalListener
{
    public function __construct(
        private Security $security,
        private Delegation $delegation,
        private Labels $labels,
        private Environment $twig,
        private Permissions $permissions,
        private ProtectedPermissions $protected,
    ) {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        $refusal = $event->getThrowable();

        if (Routes::ADMIN !== $request->attributes->get(ExtensionRouteLoader::GROUP) || !$refusal instanceof HttpExceptionInterface || Response::HTTP_FORBIDDEN !== $refusal->getStatusCode() || !$this->security->getUser() instanceof \Symfony\Component\Security\Core\User\UserInterface) {
            return;
        }

        $member = !$this->security->isGranted(AdminAccessListener::ABILITY);
        $abilities = $member ? [AdminAccessListener::ABILITY] : $this->abilities($refusal);

        if ($this->wantsJson($request)) {
            $event->setResponse(new JsonResponse(['status' => Response::HTTP_FORBIDDEN, 'abilities' => $abilities], Response::HTTP_FORBIDDEN));

            return;
        }

        $givers = [];

        foreach ($abilities as $ability) {
            foreach ($this->delegation->giversOf($ability) as $role) {
                $givers[$role] = $this->labels->role($role);
            }
        }

        $event->setResponse(new Response($this->twig->render('@quire_admin/refused.html.twig', [
            'member' => $member,
            'abilities' => array_map($this->labels->ability(...), $abilities),
            'givers' => array_values($givers),
            'reason' => $this->reason($refusal),
            'facts' => !$member && 1 === \count($abilities) && $this->permissions->isStrict($abilities[0]) ? $this->protected->facts($abilities[0]) : null,
            'back' => $request->isMethod('GET') ? $request->getRequestUri() : null,
        ]), Response::HTTP_FORBIDDEN));
    }

    /**
     * @return list<string>
     */
    private function abilities(\Throwable $refusal): array
    {
        for ($cause = $refusal; $cause instanceof \Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof MissingAbilityException) {
                return $cause->abilities();
            }
        }

        return [];
    }

    /**
     * The refusal's own sentence, when the admin wrote one for people (e.g. "You can't suspend yourself"):
     * not the firewall's generic "Access Denied.".
     */
    private function reason(\Throwable $refusal): ?string
    {
        return $refusal->getPrevious() instanceof AccessDeniedException || '' === $refusal->getMessage() ? null : $refusal->getMessage();
    }

    private function wantsJson(Request $request): bool
    {
        return 'json' === $request->getPreferredFormat(null) || 'json' === $request->getRequestFormat(null) || $request->isXmlHttpRequest();
    }
}
