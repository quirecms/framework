<?php

declare(strict_types=1);

namespace Quire\Http\Controller;

use Quire\PersonalData\Internal\PersonalDataRequests;
use Quire\PersonalData\Job\RunPersonalDataRequest;
use Quire\Storage\ObjectStore;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\MessageBusInterface;
use Twig\Environment;

/**
 * The links mailed to a person who asked for their data: confirming the request, and downloading the
 * export. Opening a link only shows a button: mail scanners that open links neither confirm nor use up
 * a download. The secret in the link is the only key, kept as a hash.
 *
 * @internal
 */
#[AsController]
final readonly class PersonalDataController
{
    public const string CONFIRM_ROUTE = 'quire_personal_data_confirm';

    public const string DOWNLOAD_ROUTE = 'quire_personal_data_download';

    public function __construct(
        private PersonalDataRequests $requests,
        private ObjectStore $store,
        private MessageBusInterface $bus,
        private Environment $twig,
    ) {
    }

    public function confirm(Request $request, string $id, string $secret): Response
    {
        if (!$request->isMethod('POST')) {
            if (!$this->requests->mayConfirm($id, $secret)) {
                return $this->expired();
            }

            return $this->render('personal_data/confirm.html.twig', ['kind' => $this->requests->get($id)['kind']]);
        }

        if (!$this->requests->confirm($id, $secret)) {
            return $this->expired();
        }

        $kind = $this->requests->get($id)['kind'];
        $this->bus->dispatch(new RunPersonalDataRequest($id));

        return $this->render('personal_data/confirmed.html.twig', ['kind' => $kind]);
    }

    public function download(Request $request, string $id, string $secret): Response
    {
        $objectId = $this->requests->download($id, $secret, take: $request->isMethod('POST'));
        $object = null === $objectId ? null : $this->store->find($objectId);

        if (!$object instanceof \Quire\Storage\StoredObject) {
            return $this->expired();
        }

        if (!$request->isMethod('POST')) {
            return $this->render('personal_data/download.html.twig', ['downloads' => PersonalDataRequests::DOWNLOADS]);
        }

        $stream = $this->store->read($object);
        $response = new StreamedResponse(static function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        });
        $response->headers->set('Content-Type', 'application/zip');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition('attachment', 'personal-data.zip'));
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return PrivatePage::secure($response);
    }

    private function expired(): Response
    {
        return $this->render('personal_data/link_expired.html.twig', [], Response::HTTP_GONE);
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function render(string $template, array $variables, int $status = Response::HTTP_OK): Response
    {
        $response = PrivatePage::secure(new Response($this->twig->render($template, $variables), $status));
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
