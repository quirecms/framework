<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Admin;

use Psr\Clock\ClockInterface;
use Quire\Admin\Controller\SchemaController;
use Quire\Admin\Security\ConfirmGuard;
use Quire\Audit\AuditLog;
use Quire\Clock\Instant;
use Quire\Forms\FormsSettings;
use Quire\Forms\Internal\Delivery\Links;
use Quire\Forms\Internal\FormDefinition;
use Quire\Forms\Internal\FormKind;
use Quire\Forms\Internal\Forms;
use Quire\Forms\Internal\Recipients;
use Quire\Forms\Internal\Retention;
use Quire\Forms\Internal\SubmissionRows;
use Quire\Forms\Internal\Submissions;
use Quire\Permission\Exception\MissingAbilityException;
use Quire\Schema\Internal\SchemaRevisions;
use Quire\User\Mail\MailSetup;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Forms in the admin: each form's submissions, one submission as it was sent, its values' removal dates, a
 * CSV export and deleting one. Submissions are personal data: exporting and deleting ask the person to
 * confirm it's them, and both are in the audit log.
 *
 * @internal
 */
final readonly class SubmissionsController
{
    public const string ABILITY = 'quire-forms.submissions.manage';

    public const string ROUTE = 'quire_forms_admin';

    public const string CSRF_TOKEN = 'quire_forms_admin';

    public const string AUDIT_EXPORTED = 'quire-forms.submissions_exported';

    public const string AUDIT_DELETED = 'quire-forms.submission_deleted';

    private const int PER_PAGE = 50;

    public function __construct(
        private Security $security,
        private SchemaRevisions $revisions,
        private Links $links,
        private Environment $twig,
        private Forms $forms,
        private Submissions $submissions,
        private Retention $retention,
        private ConfirmGuard $confirm,
        private CsrfTokenManagerInterface $csrf,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private AuditLog $audit,
        private ClockInterface $clock,
        private Recipients $recipients,
        private MailSetup $mail,
    ) {
    }

    public function index(): Response
    {
        $this->assertAllowed();
        $counts = $this->submissions->counts();
        $rows = [];

        foreach ($this->forms->all() as $form) {
            $rows[$form->name] = ['name' => $form->name, 'label' => $form->label, 'count' => $counts[$form->name]['count'] ?? 0, 'built' => true, 'made_here' => null !== $form->document];
        }

        // Forms made in the admin that the build left out, so they can be changed
        foreach ($this->revisions->head()[1] as $document) {
            if (\is_array($document) && FormKind::NAME === ($document['kind'] ?? null) && \is_string($document['name'] ?? null) && !isset($rows[$document['name']])) {
                $rows[$document['name']] = ['name' => $document['name'], 'label' => \is_string($document['label'] ?? null) ? $document['label'] : $document['name'], 'count' => $counts[$document['name']]['count'] ?? 0, 'built' => false, 'made_here' => true];
            }
        }

        // Forms no longer on the site keep their submissions until they expire, or are deleted
        foreach ($counts as $name => $count) {
            $rows[$name] ??= ['name' => $name, 'label' => $count['label'], 'count' => $count['count'], 'built' => false, 'made_here' => false];
        }

        return $this->render('index', ['forms' => array_values($rows), 'may_build' => $this->security->isGranted(SchemaController::ABILITY), 'sentences' => [FormsSettings::NOTIFY_TO => $this->whoGetsThem()]]);
    }

    /**
     * Who new messages really go to, for the setting's sentence: without an address it's the site's admins.
     */
    private function whoGetsThem(): string
    {
        $listed = $this->recipients->listed();
        $nobody = [] === $this->recipients->of([]);
        $recipients = match (true) {
            [] !== $listed => implode(', ', $listed),
            $nobody => $this->translator->trans('no one', [], 'quire-forms'),
            default => $this->translator->trans('the site\'s admins', [], 'quire-forms'),
        };
        $sentence = $this->translator->trans($nobody || $this->mail->configured() ? 'New messages are emailed to [{recipients}].' : 'This site can\'t send email, so new messages are only kept here. Once it can, they go to [{recipients}].', ['recipients' => $recipients], 'quire-forms');
        if ($nobody) {
            $sentence .= ' '.$this->translator->trans('They\'re still kept here, under Forms.', [], 'quire-forms');
        }

        $own = \count(array_filter($this->forms->all(), static fn (FormDefinition $form): bool => [] !== $form->notify));

        return 0 === $own ? $sentence : $sentence.' '.$this->translator->trans('{count, plural, one {# form uses its own addresses.} other {# forms use their own addresses.}}', ['count' => $own], 'quire-forms');
    }

    public function form(Request $request, string $name): Response
    {
        $this->assertAllowed();
        $label = $this->label($name);
        $page = max(1, $request->query->getInt('page', 1));
        ['rows' => $rows, 'total' => $total] = $this->submissions->page($name, $page, self::PER_PAGE);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));

        return $this->render('form', [
            'name' => $name,
            'label' => $label,
            'submissions' => array_map(static fn (array $submission): array => [
                'id' => $submission['id'],
                'received' => Instant::parse($submission['created_at']),
                'from' => $submission['subject_email'],
                'summary' => mb_strimwidth(implode(' · ', array_column(SubmissionRows::of($submission['definition'], $submission['values']), 'value')), 0, 120, '…'),
            ], $rows),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ]);
    }

    public function submission(string $name, string $id): Response
    {
        $this->assertAllowed();
        $submission = $this->find($name, $id);
        $received = Instant::parse($submission['created_at']);
        $days = $this->retention->days($submission['definition']);
        // What the visitor was told each value is for: the version is the record of it
        $purposes = [];
        // Which are long texts, and which says who it's from: a field named "name"
        $types = [];
        $sender = null;

        foreach (Retention::fields($submission['definition']) as $field) {
            $privacy = $field['privacy'] ?? null;
            $types[$field['id']] = $field['type'] ?? null;
            $sender = 'name' === ($field['name'] ?? null) ? $field['id'] : $sender;
            $purposes[$field['id']] = \is_array($privacy) && \is_string($privacy['purpose'] ?? null) && '' !== $privacy['purpose'] ? $privacy['purpose'] : null;
        }

        $rows = array_map(static fn (array $row): array => [...$row, 'long' => 'text' === $types[$row['id']], 'removed' => $received->modify(\sprintf('+%d days', $days[$row['id']] ?? 0)), 'purpose' => $purposes[$row['id']] ?? null], SubmissionRows::of($submission['definition'], $submission['values']));
        $sent = null === $sender ? '' : trim(array_find($rows, static fn (array $row): bool => $row['id'] === $sender)['value'] ?? '');

        return $this->render('submission', [
            // Who it's from, as they wrote it; once that's removed, their address, and then only when it came
            'from' => '' !== $sent ? mb_strimwidth((string) preg_replace('/\s+/u', ' ', $sent), 0, 80, '…') : $submission['subject_email'],
            'beside' => $this->submissions->beside($name, $id),
            'name' => $name,
            'label' => $this->label($name),
            'submission' => $submission,
            'received' => $received,
            'rows' => $rows,
            // A form that delivers a file: the links it mailed
            'links' => array_map(static fn (array $link): array => [...$link, 'sent' => Instant::parse($link['created_at']), 'until' => Instant::parse($link['expires_at'])], $this->links->of($id)),
        ]);
    }

    public function export(Request $request, string $name): Response
    {
        $this->assertAllowed();
        $label = $this->label($name);
        $confirm = $this->confirm->required($request, $this->urls->generate(self::ROUTE.'_form', ['name' => $name]));

        if ($confirm instanceof RedirectResponse) {
            return $confirm;
        }

        $this->audit->record(self::AUDIT_EXPORTED, 'form', $name, $label);
        $columns = CsvExport::columns($this->submissions->versions($name));
        $submissions = $this->submissions->each($name);
        $received = $this->translator->trans('Received', [], 'quire-forms');
        $response = new StreamedResponse(static function () use ($columns, $submissions, $received): void {
            $out = fopen('php://output', 'w');
            \assert(\is_resource($out));
            CsvExport::write($out, $columns, $submissions, $received);
            fclose($out);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', \sprintf('attachment; filename="%s-%s.csv"', $name, $this->clock->now()->format('Y-m-d')));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    public function delete(Request $request, string $name, string $id): Response
    {
        $this->assertAllowed();
        $submission = $this->find($name, $id);
        $back = $this->urls->generate(self::ROUTE.'_submission', ['name' => $name, 'id' => $id]);
        $confirm = $this->confirm->required($request, $request->isMethod('POST') ? $back : null);

        if ($confirm instanceof RedirectResponse) {
            return $confirm;
        }

        if (!$request->isMethod('POST')) {
            return $this->render('delete', ['name' => $name, 'label' => $this->label($name), 'submission' => $submission, 'received' => Instant::parse($submission['created_at'])]);
        }

        if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form expired. Go back, reload the page and try again.');
        }

        if ($this->submissions->delete($id)) {
            // Who sent it isn't copied into the log: the entry points to what was deleted
            $this->audit->record(self::AUDIT_DELETED, 'form_submission', $id, $this->label($name), ['form' => $name]);
        }

        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);
        $session->getFlashBag()->add('success', $this->translator->trans('The submission was deleted.', [], 'quire-forms'));

        return new RedirectResponse($this->urls->generate(self::ROUTE.'_form', ['name' => $name]), Response::HTTP_SEE_OTHER);
    }

    private function assertAllowed(): void
    {
        if (!$this->security->isGranted(self::ABILITY)) {
            throw MissingAbilityException::of(self::ABILITY, $this->translator->trans('Seeing form submissions takes the right to do so.', [], 'quire-forms'));
        }
    }

    private function label(string $name): string
    {
        $form = $this->forms->get($name);

        if ($form instanceof FormDefinition) {
            return $form->label;
        }

        return $this->submissions->counts()[$name]['label'] ?? throw new NotFoundHttpException('No such form.');
    }

    /**
     * @return array{id: string, form: string, values: array<string, mixed>, subject_email: ?string, created_at: string, definition: array<string, mixed>}
     */
    private function find(string $name, string $id): array
    {
        $submission = $this->submissions->find($id);

        if (null === $submission || $submission['form'] !== $name) {
            throw new NotFoundHttpException('No such submission.');
        }

        return $submission;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(string $template, array $context): Response
    {
        $response = new Response($this->twig->render('@quire_forms/admin/'.$template.'.html.twig', $context));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
