<?php

declare(strict_types=1);

namespace Quire\Http\Controller;

use Quire\Http\SiteAddress;
use Quire\SecurityTxt\SecurityTxt;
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
    public function __invoke(): Response
    {
        // Only the configured address, never the request's Host, which a client chooses: the file is cached
        // publicly. Without one, the fields that would name the site are left out.
        $site = $this->address->configured();
        $text = $this->securityTxt->render(null === $site ? null : $site.'/.well-known/security.txt', $site);

        if (null === $text) {
            throw new NotFoundHttpException('The site has no security contacts.');
        }

        $response = new Response($text, Response::HTTP_OK, ['Content-Type' => 'text/plain; charset=utf-8']);
        $response->setPublic();
        $response->setMaxAge(3600);

        return $response;
    }
}
