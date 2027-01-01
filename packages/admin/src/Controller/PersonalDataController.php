<?php

declare(strict_types=1);

namespace Quire\Admin\Controller;

use Doctrine\DBAL\Connection;
use Quire\Admin\Security\ConfirmGuard;
use Quire\Clock\Instant;
use Quire\Mail\MailNotConfiguredException;
use Quire\Permission\Exception\MissingAbilityException;
use Quire\PersonalData\EmailAddress;
use Quire\PersonalData\Internal\AccountData;
use Quire\PersonalData\Internal\PersonalDataDelivery;
use Quire\PersonalData\Internal\PersonalDataRequests;
use Quire\PersonalData\Job\RunPersonalDataRequest;
use Quire\Storage\ObjectStore;
use Quire\Translation\Labels;
use Quire\User\CurrentUser;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Requests for a person's data: the list, a new request (checked by a link mailed to the address, or by
 * the admin another way, with a note), and each request's result. A strict ability, so admins have it only
 * when granted; erasing and downloading an export also need a fresh "Confirm it's you".
 *
 * @internal
 */
final readonly class PersonalDataController
{
    public const string ABILITY = PersonalDataRequests::ABILITY;

    private const string CSRF_TOKEN = 'quire_admin_personal_data';

    public function __construct(
        private PersonalDataRequests $requests,
        private PersonalDataDelivery $delivery,
        private AccountData $accounts,
        private ObjectStore $store,
        private Connection $connection,
        private CurrentUser $currentUser,
        private MessageBusInterface $bus,
        private ConfirmGuard $confirm,
        private Security $security,
        private UrlGeneratorInterface $urls,
        private CsrfTokenManagerInterface $csrf,
        private TranslatorInterface $translator,
        private Environment $twig,
        private Labels $labels,
    ) {
    }

    public function __invoke(): Response
    {
        $this->assertAllowed();
        $rows = $this->connection->fetchAllAssociative('SELECT id, kind, status, email, created_at FROM quire.personal_data_request ORDER BY created_at DESC LIMIT 200');

        return new Response($this->twig->render('@quire_admin/personal_data/list.html.twig', [
            'requests' => array_map(static fn (array $row): array => [...$row, 'created_at' => self::at($row['created_at'])], $rows),
        ]));
    }

    public function create(Request $request): Response
    {
        $this->assertAllowed();
        $values = ['kind' => PersonalDataRequests::EXPORT, 'email' => '', 'verification' => 'email', 'note' => ''];
        $errors = [];

        if ($request->isMethod('POST')) {
            $this->assertToken($request);
            $values = [
                'kind' => PersonalDataRequests::ERASE === $request->request->getString('kind') ? PersonalDataRequests::ERASE : PersonalDataRequests::EXPORT,
                'email' => trim($request->request->getString('email')),
                'verification' => 'admin' === $request->request->getString('verification') ? 'admin' : 'email',
                'note' => trim($request->request->getString('note')),
            ];

            // Erasing can't be undone: confirmed it's them first
            if (PersonalDataRequests::ERASE === $values['kind'] && ($confirm = $this->confirm->required($request, $this->urls->generate('quire_admin_personal_data_new'))) instanceof RedirectResponse) {
                return $confirm;
            }

            $email = null;

            try {
                $email = EmailAddress::parse($values['email']);
            } catch (\InvalidArgumentException) {
                $errors['email'] = $this->translator->trans('Enter the person\'s email address, e.g. ada@example.org.', [], 'quire-admin');
            }

            if ('admin' === $values['verification'] && ('' === $values['note'] || mb_strlen($values['note']) > 1000)) {
                $errors['note'] = $this->translator->trans('Say how you checked it\'s them, e.g. "Asked in person at the office on 3 May".', [], 'quire-admin');
            }

            if ([] === $errors) {
                $id = $this->requests->create($values['kind'], $email, 'admin' === $values['verification'] ? PersonalDataRequests::BY_ADMIN : null, '' === $values['note'] ? null : $values['note'], $this->currentUser->get()?->id);

                if ('admin' === $values['verification']) {
                    $this->bus->dispatch(new RunPersonalDataRequest($id));
                    $this->flash($request, 'success', $this->translator->trans('The request is running. Its result shows here.', [], 'quire-admin'));
                } else {
                    try {
                        $this->delivery->sendConfirmation($id);
                        $this->flash($request, 'success', $this->translator->trans('We emailed the person a link to confirm it. It runs once they do.', [], 'quire-admin'));
                    } catch (MailNotConfiguredException) {
                        $this->requests->end($id, PersonalDataRequests::EXPIRED);
                        $errors['verification'] = $this->translator->trans('The site sends no emails, so it can\'t ask the person to confirm. Check it\'s them another way.', [], 'quire-admin');
                    }
                }

                if (!isset($errors['verification'])) {
                    return new RedirectResponse($this->urls->generate('quire_admin_personal_data_request', ['id' => $id]), Response::HTTP_SEE_OTHER);
                }
            }
        }

        return new Response($this->twig->render('@quire_admin/personal_data/new.html.twig', ['values' => $values, 'errors' => $errors]), [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function show(string $id): Response
    {
        $this->assertAllowed();
        $row = $this->row($id);
        $progress = \is_string($row['progress']) ? (array) json_decode($row['progress'], true) : [];
        $email = \is_string($row['email']) ? $row['email'] : null;
        $account = null;

        if (PersonalDataRequests::NEEDS_ADMIN === $row['status'] && null !== $email) {
            $account = $this->accounts->userId(EmailAddress::parse($email));
        }

        return new Response($this->twig->render('@quire_admin/personal_data/show.html.twig', [
            'request' => $row,
            // What it is, naming whom it's about until the address is forgotten
            'title' => $this->translator->trans(match (true) {
                'export' === $row['kind'] && null !== $email => 'Copy the data of {email}',
                'export' === $row['kind'] => 'Copy of a person\'s data',
                null !== $email => 'Erase the data of {email}',
                default => 'Erasure of a person\'s data',
            }, ['email' => $email ?? ''], 'quire-admin'),
            'parts' => array_map($this->part(...), PersonalDataDelivery::parts($progress)),
            'account' => $account,
            'downloadable' => \is_string($row['export_object_id']) && $this->store->find($row['export_object_id']) instanceof \Quire\Storage\StoredObject,
        ]));
    }

    public function act(Request $request, string $id, string $action): RedirectResponse
    {
        $this->assertAllowed();
        $this->assertToken($request);
        $row = $this->row($id);
        $back = $this->urls->generate('quire_admin_personal_data_request', ['id' => $id]);

        if ('run' === $action && PersonalDataRequests::FAILED === $row['status']) {
            $this->bus->dispatch(new RunPersonalDataRequest($id));
            $this->flash($request, 'success', $this->translator->trans('The request runs again, from where it stopped.', [], 'quire-admin'));
        } elseif ('close' === $action && PersonalDataRequests::NEEDS_ADMIN === $row['status']) {
            $note = trim($request->request->getString('note'));

            if ('' === $note || mb_strlen($note) > 1000) {
                $this->flash($request, 'error', $this->translator->trans('Say what was done, e.g. "Account deleted, posts given to Grace".', [], 'quire-admin'));
            } else {
                $this->requests->close($id, $note, $this->currentUser->get()?->id);
                $this->flash($request, 'success', $this->translator->trans('The request is closed, and its email address forgotten.', [], 'quire-admin'));
            }
        }

        return new RedirectResponse($back, Response::HTTP_SEE_OTHER);
    }

    public function download(Request $request, string $id): Response
    {
        $this->assertAllowed();

        // The export is everything about a person: confirmed it's them first
        if (($confirm = $this->confirm->required($request)) instanceof RedirectResponse) {
            return $confirm;
        }

        $row = $this->row($id);
        $object = \is_string($row['export_object_id']) ? $this->store->find($row['export_object_id']) : null;

        if (!$object instanceof \Quire\Storage\StoredObject) {
            throw new NotFoundHttpException('The export was deleted, or isn\'t ready.');
        }

        $stream = $this->store->read($object);
        $response = new StreamedResponse(static function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        });
        $response->headers->set('Content-Type', 'application/zip');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition('attachment', 'personal-data.zip'));
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $id): array
    {
        $row = $this->connection->fetchAssociative('SELECT r.*, u.display_name AS created_by_name FROM quire.personal_data_request r LEFT JOIN quire.app_user u ON u.id = r.created_by WHERE r.id = ?', [$id]);

        if (false === $row) {
            throw new NotFoundHttpException('No such request.');
        }

        return [...$row, 'created_at' => self::at($row['created_at'])];
    }

    /**
     * A part in the page's language: its name and reasons are saved in English, and translated by its owner,
     * which its ID starts with ("quire-forms.submissions").
     *
     * @param array{id: string, label: string, exported: int, removed: int, retained: int, reasons: list<string>} $part
     *
     * @return array{id: string, label: string, exported: int, removed: int, retained: int, reasons: list<string>}
     */
    private function part(array $part): array
    {
        $owner = (string) strstr($part['id'], '.', true);

        return [
            ...$part,
            'label' => '' === $part['label'] ? $this->translator->trans('Something from an extension this site no longer has', [], 'quire-admin') : $this->labels->owned($part['label'], $owner),
            'reasons' => array_map(fn (string $reason): string => $this->labels->owned($reason, $owner), $part['reasons']),
        ];
    }

    private static function at(mixed $value): \DateTimeImmutable
    {
        return \is_string($value) ? Instant::parse($value) : throw new \UnexpectedValueException('A request without its time.');
    }

    private function assertAllowed(): void
    {
        if (!$this->security->isGranted(self::ABILITY)) {
            throw MissingAbilityException::of(self::ABILITY, $this->translator->trans('Answering requests for a person\'s data takes the right to do so, which admins too must be granted.', [], 'quire-admin'));
        }
    }

    private function assertToken(Request $request): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form expired. Reload the page and try again.');
        }
    }

    private function flash(Request $request, string $type, string $message): void
    {
        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);
        $session->getFlashBag()->add($type, $message);
    }
}
