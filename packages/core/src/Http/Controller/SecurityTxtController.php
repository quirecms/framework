<?php

declare(strict_types=1);

namespace Quire\Http\Controller;

use Quire\Http\SiteAddress;
use Quire\SecurityTxt\SecurityTxt;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * /.well-known/security.txt (RFC 9116), while the site has security contacts. A file of the site's own in
 * public/ is served by the web server before this.
 */
#[AsController]
final readonly class SecurityTxtController
{
    public const string ROUTE = 'quire_security_txt';

    public function __construct(
        private SecurityTxt $securityTxt,
        private SiteAddress $address,
    ) {
    }

    #[Route('/.well-known/security.txt', name: self::ROUTE, methods: ['GET', 'HEAD'])]
    public function __invoke(Request $request): Response
    {
        // The configured address, not the request's Host, which a client chooses (and this is cached publicly).
        $site = $this->address->configured() ?? rtrim($request->getSchemeAndHttpHost().$request->getBasePath(), '/');
        $text = $this->securityTxt->render($this->address->generate(self::ROUTE), $site);

        if (null === $text) {
            throw new NotFoundHttpException('The site has no security contacts.');
        }

        $response = new Response($text, Response::HTTP_OK, ['Content-Type' => 'text/plain; charset=utf-8']);
        $response->setPublic();
        $response->setMaxAge(3600);

        return $response;
    }
}
