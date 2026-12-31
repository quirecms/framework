<?php

declare(strict_types=1);

namespace Quire\Admin\Controller;

use Psr\Clock\ClockInterface;
use Quire\Action\Actions;
use Quire\Action\Exception\ActionDeniedException;
use Quire\Action\Exception\InvalidArgumentsException;
use Quire\Admin\Permission\AbilityCatalog;
use Quire\Admin\Permission\ProtectedPermissions;
use Quire\Admin\Security\ConfirmGuard;
use Quire\Permission\Access;
use Quire\Permission\Delegation;
use Quire\Permission\Exception\MissingAbilityException;
use Quire\Permission\Permissions;
use Quire\Permission\StrictGrants;
use Quire\Permission\ViewAs;
use Quire\Routing\AdminAccessListener;
use Quire\Settings\Settings;
use Quire\Translation\Labels;
use Quire\User\CreateUser;
use Quire\User\CurrentUser;
use Quire\User\Exception\InvalidUserException;
use Quire\User\Exception\UserNotFoundException;
use Quire\User\Invitation;
use Quire\User\Invitations;
use Quire\User\Mail\UserMailer;
use Quire\User\Role;
use Quire\User\UpdateUser;
use Quire\User\User;
use Quire\User\UserRepository;
use Quire\User\UserWriter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The site's users: a list to search, adding them (invited by email to choose their password), changing
 * them, suspending and deleting them, through the same services as the quire:user:* commands.
 *
 * @internal
 */
final readonly class UsersController
{
    public const string ABILITY = 'quire.users.manage';

    /** The role filter's "has a protected permission": no role's name has a colon */
    public const string PROTECTED = ':protected';

    private const string CSRF_TOKEN = 'quire_admin_users';

    private const array STATUSES = ['active', 'invited', 'suspended'];

    private const int PER_PAGE = 50;

    private const array SORTS = ['name', 'username', 'created', 'login'];

    /** How long people who joined are marked "new" */
    private const string NEW_FOR = '-7 days';

    public function __construct(
        private UserRepository $users,
        private UserWriter $writer,
        private Invitations $invitations,
        private CurrentUser $currentUser,
        private Settings $settings,
        private Security $security,
        private UrlGeneratorInterface $urls,
        private CsrfTokenManagerInterface $csrf,
        private TranslatorInterface $translator,
        private Environment $twig,
        private Actions $actions,
        private AbilityCatalog $abilities,
        private ViewAs $viewAs,
        private Access $access,
        private Delegation $delegation,
        private Permissions $permissions,
        private StrictGrants $grants,
        private ConfirmGuard $confirm,
        private ProtectedPermissions $protected,
        private UserMailer $mailer,
        private Labels $labels,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $this->assertAllowed();
        $query = $request->query;
        $roles = $this->ordinaryRoles();
        [$role, $status] = [$query->getString('role'), $query->getString('status')];
        $state = [
            'role' => self::PROTECTED === $role || isset($roles[$role]) ? $role : '',
            'status' => \in_array($status, self::STATUSES, true) ? $status : '',
            'q' => trim($query->getString('q')),
            'sort' => \in_array(ltrim($query->getString('sort'), '-'), self::SORTS, true) ? $query->getString('sort') : 'name',
        ];
        $number = max(1, $query->getInt('page', 1));
        $sort = ltrim($state['sort'], '-');
        $protected = $this->rolesWithProtected();
        $result = $this->users->search(
            '' === $state['q'] ? null : $state['q'],
            match ($state['role']) {
                '' => null,
                self::PROTECTED => $protected,
                default => $state['role'],
            },
            match ($state['status']) {
                '' => null,
                'suspended' => User::SUSPENDED,
                default => User::ACTIVE,
            },
            $sort,
            str_starts_with($state['sort'], '-'),
            self::PER_PAGE,
            ($number - 1) * self::PER_PAGE,
            match ($state['status']) {
                'invited' => true,
                'active' => false,
                default => null,
            },
        );
        $url = fn (array $changes): string => $this->urls->generate('quire_admin_users', array_filter([...$state, 'page' => null, ...$changes], static fn (mixed $value): bool => null !== $value && '' !== $value && 'name' !== $value && 1 !== $value));
        $pending = $this->invitations->pending(array_map(static fn (User $user): string => $user->id, $result['users']));
        $next = $number * self::PER_PAGE < $result['total'] ? $url(['page' => $number + 1]) : null;
        $variables = [
            'rows' => array_map(fn (User $user): array => $this->row($user, $pending[$user->id] ?? null), $result['users']),
            'rows_template' => '@quire_admin/users/_rows.html.twig',
            'page' => ['page' => $number, 'perPage' => self::PER_PAGE, 'total' => $result['total']],
            'roles' => $roles,
            'invitation_problem' => $this->invitations->unavailableReason(),
            // Where a row's action comes back to: the list, also from rows added to it
            'back' => $url(['page' => null]),
            'next_url' => $next,
            'more_url' => $next,
        ];

        // The next page, as you scroll: its rows, appended
        if ($number > 1 && str_contains($request->headers->get('Accept', ''), 'text/vnd.turbo-stream.html')) {
            return new Response($this->twig->render('@quire_admin/content/_more.stream.html.twig', $variables), headers: ['Content-Type' => 'text/vnd.turbo-stream.html; charset=UTF-8']);
        }

        return new Response($this->twig->render('@quire_admin/users/list.html.twig', [
            ...$variables,
            'state' => $state,
            'filters' => [
                $this->filter('role', $this->translator->trans('Role', [], 'quire-admin'), $this->translator->trans('Any role', [], 'quire-admin'), $this->roleChoices($roles, $protected), $state, $url),
                $this->filter('status', $this->translator->trans('Status', [], 'quire-admin'), $this->translator->trans('Any status', [], 'quire-admin'), $this->statusChoices(), $state, $url),
            ],
            'total' => array_sum($this->users->countByStatus()),
            'filtered' => '' !== $state['q'] || '' !== $state['role'] || '' !== $state['status'],
            'columns' => array_map(static fn (string $column): array => [
                'id' => $column,
                'sorted' => $sort === $column ? (str_starts_with($state['sort'], '-') ? 'desc' : 'asc') : null,
                'sort_url' => $url(['sort' => $sort === $column && !str_starts_with($state['sort'], '-') ? '-'.$column : $column]),
            ], ['name', 'login']),
            'clear_url' => $url(['q' => '', 'role' => '', 'status' => '']),
            'previous_url' => $number > 1 ? $url(['page' => $number - 1]) : null,
        ]));
    }

    /**
     * A filter of the list, one choice at a time: "any" first, then those someone has, and the one chosen.
     *
     * @param list<array{value: string, label: string, count: int}> $choices
     * @param array<string, string>                                 $state
     * @param \Closure(array<string, string|int|null>): string      $url
     *
     * @return array{id: string, label: string, current: string, chosen: bool, options: list<array{label: string, count: ?int, url: string, current: bool}>}
     */
    private function filter(string $id, string $label, string $any, array $choices, array $state, \Closure $url): array
    {
        $options = [['label' => $any, 'count' => null, 'url' => $url([$id => '']), 'current' => '' === $state[$id]]];

        foreach ($choices as $choice) {
            if ($choice['count'] > 0 || $choice['value'] === $state[$id]) {
                $options[] = ['label' => $choice['label'], 'count' => $choice['count'], 'url' => $url([$id => $choice['value']]), 'current' => $choice['value'] === $state[$id]];
            }
        }

        return [
            'id' => $id,
            'label' => $label,
            'current' => array_find($options, static fn (array $option): bool => $option['current'])['label'] ?? $any,
            'chosen' => '' !== $state[$id],
            'options' => $options,
        ];
    }

    /**
     * @param array<string, string> $roles
     * @param list<string>          $protected
     *
     * @return list<array{value: string, label: string, count: int}>
     */
    private function roleChoices(array $roles, array $protected): array
    {
        $counts = $this->users->countByRole();
        $choices = [];

        foreach ($roles as $role => $label) {
            $choices[] = ['value' => $role, 'label' => $label, 'count' => $counts[$role] ?? 0];
        }

        $holders = [] === array_intersect_key($counts, array_flip($protected)) ? 0 : $this->users->search(role: $protected, limit: 1)['total'];
        $choices[] = ['value' => self::PROTECTED, 'label' => $this->translator->trans('Has a protected permission', [], 'quire-admin'), 'count' => $holders];

        return $choices;
    }

    /**
     * @return list<array{value: string, label: string, count: int}>
     */
    private function statusChoices(): array
    {
        $counts = $this->users->countByStatus();

        return [
            ['value' => 'active', 'label' => $this->translator->trans('users.status.active', [], 'quire-admin'), 'count' => $counts['active']],
            ['value' => 'invited', 'label' => $this->translator->trans('Invited, not joined', [], 'quire-admin'), 'count' => $counts['invited']],
            ['value' => 'suspended', 'label' => $this->translator->trans('users.status.suspended', [], 'quire-admin'), 'count' => $counts['suspended']],
        ];
    }

    /**
     * Invites people by email, as the role chosen: each one is added, then invited. A page of its own; with
     * JavaScript, its form opens in a dialog. Nobody is invited while an address is wrong.
     */
    public function inviteMany(Request $request): Response
    {
        $this->assertAllowed();
        // Before anything is typed, so that nothing typed is lost
        $confirm = $this->confirm->required($request, $this->urls->generate('quire_admin_users_invite'));

        if ($confirm instanceof RedirectResponse) {
            return $confirm;
        }

        if (!$request->isMethod('POST')) {
            return $this->inviteForm('', null, []);
        }

        $this->assertToken($request);
        $typed = $request->request->getString('emails');
        $parts = preg_split('/[\s,;]+/u', $typed);
        $parts = array_filter(false === $parts ? [] : $parts, static fn (string $email): bool => '' !== $email);
        // Once each, however it's written
        $emails = array_values(array_intersect_key($parts, array_unique(array_map(mb_strtolower(...), $parts))));
        $role = $request->request->getString('role');
        $roles = isset($this->ordinaryRoles()[$role]) ? [$role] : [];
        $wrong = array_values(array_filter($emails, static fn (string $email): bool => \strlen($email) > 254 || false === filter_var($email, \FILTER_VALIDATE_EMAIL)));
        $beyond = $this->rolesBeyond($roles);
        $errors = array_filter([
            'emails' => match (true) {
                [] === $emails => $this->translator->trans('Enter the emails of the people to invite.', [], 'quire-admin'),
                [] !== $wrong => $this->translator->trans('{count, plural, one {{addresses} isn\'t an email address.} other {These aren\'t email addresses: {addresses}.}}', ['count' => \count($wrong), 'addresses' => implode(', ', array_map(static fn (string $email): string => '“'.$email.'”', $wrong))], 'quire-admin'),
                default => null,
            },
            'role' => [] !== $beyond ? $this->rolesRefusal($beyond) : $this->protectedRoles($roles),
        ], static fn (?string $error): bool => null !== $error);

        if ([] !== $errors) {
            return $this->inviteForm($typed, $role, $errors);
        }

        [$invited, $here, $problems] = [0, [], []];

        foreach ($emails as $email) {
            $user = $this->users->findByEmail($email);

            // They sign in already: a link to choose a password would only confuse them
            if (null !== $user?->passwordHash) {
                $here[] = $user->displayName;
                continue;
            }

            try {
                $this->actions->run('user.invite', ['users' => [$email], 'roles' => $roles]);
                ++$invited;
            } catch (ActionDeniedException $e) {
                throw new AccessDeniedHttpException($e->getMessage(), $e);
            } catch (InvalidUserException $e) {
                $problems[] = $email.': '.implode(' ', $e->violations);
            } catch (InvalidArgumentsException $e) {
                $problems[] = $email.': '.implode(' ', $e->errors);
            } catch (TransportExceptionInterface|\InvalidArgumentException|\LogicException $e) {
                $problems[] = $email.': '.$e->getMessage();
            }
        }

        if ($invited > 0) {
            $this->flash($request, 'success', $this->translator->trans('{count, plural, one {Invited # person} other {Invited # people}} by email to choose a password. The link works for seven days.', ['count' => $invited], 'quire-admin'));
        }

        if ([] !== $here) {
            $this->flash($request, 'success', $this->translator->trans('{count, plural, one {{names} has an account already, so nothing was sent to them.} other {These have an account already, so nothing was sent to them: {names}.}}', ['count' => \count($here), 'names' => implode(', ', $here)], 'quire-admin'));
        }

        if ([] !== $problems) {
            $this->flash($request, 'error', $this->translator->trans('These couldn\'t be invited: {problems}', ['problems' => implode('; ', $problems)], 'quire-admin'));
        }

        return $this->redirect('quire_admin_users', $invited > 0 ? ['status' => 'invited'] : []);
    }

    /**
     * @param array<string, string> $errors By field: emails, role
     */
    private function inviteForm(string $emails, ?string $role, array $errors): Response
    {
        $roles = $this->ordinaryRoles();

        return new Response($this->twig->render('@quire_admin/users/invite.html.twig', [
            'emails' => $emails,
            'roles' => $roles,
            // The least a role gives is the one offered
            'role' => null !== $role && isset($roles[$role]) ? $role : (isset($roles[Role::MEMBER]) ? Role::MEMBER : array_key_first($roles)),
            'sentences' => array_map($this->abilities->sentence(...), array_combine(array_keys($roles), array_keys($roles))),
            'errors' => $errors,
            'invitation_problem' => $this->invitations->unavailableReason(),
        ]), [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * A user as the list shows them: their status, and the one thing to do about it.
     *
     * @return array{user: User, status: string, new: bool, invitation: ?Invitation, roles: list<string>, protected: int}
     */
    private function row(User $user, ?Invitation $invitation): array
    {
        $now = $this->clock->now();
        $status = match (true) {
            !$user->isActive() => 'suspended',
            $invitation instanceof Invitation => $invitation->isExpired($now) ? 'expired' : 'invited',
            default => 'active',
        };

        $protected = array_unique(array_merge(...array_map($this->permissions->strictAbilitiesOf(...), $user->roles)));

        return [
            'user' => $user,
            'status' => $status,
            'new' => 'active' === $status && $user->createdAt > $now->modify(self::NEW_FOR),
            'invitation' => $invitation,
            'roles' => $this->roleLabels($user),
            'protected' => \count($protected),
        ];
    }

    public function create(Request $request): Response
    {
        $this->assertAllowed();
        $values = ['display_name' => '', 'email' => '', 'username' => '', 'roles' => [], 'password_mode' => null === $this->invitations->unavailableReason() ? 'invite' : 'none'];
        $without = 'none' === $request->query->getString('email');
        $confirm = $this->confirm->required($request, $this->urls->generate('quire_admin_user_new', $without ? ['email' => 'none'] : []));

        if ($confirm instanceof RedirectResponse) {
            return $confirm;
        }

        if (!$request->isMethod('POST')) {
            return $this->form(null, $without ? ['password_mode' => 'none'] + $values : $values, []);
        }

        $this->assertToken($request);
        $values = $this->submitted($request) + $values;
        // Nobody chooses another person's password: they're invited to choose it
        $values['password_mode'] = 'invite' === $values['password_mode'] ? 'invite' : 'none';
        $beyond = $this->rolesBeyond($values['roles']);

        if ([] !== $beyond) {
            return $this->form(null, $values, ['roles' => $this->rolesRefusal($beyond)], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $protected = $this->protectedRoles($values['roles']);

        if (null !== $protected) {
            return $this->form(null, $values, ['roles' => $protected], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ('' === trim($values['email']) && 'invite' === $values['password_mode']) {
            return $this->form(null, $values, ['email' => $this->translator->trans('An invitation goes to the user\'s email, so enter one.', [], 'quire-admin')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $user = $this->writer->create(new CreateUser(
                displayName: $values['display_name'],
                email: '' === trim($values['email']) ? null : $values['email'],
                username: '' === trim($values['username']) ? null : $values['username'],
                roles: $values['roles'],
            ));
        } catch (InvalidUserException $e) {
            return $this->form(null, $values, $e->violations, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->flash($request, 'success', $this->translator->trans('Added {name}.', ['name' => $user->displayName], 'quire-admin'));

        if ('invite' === $values['password_mode']) {
            $this->invite($request, $user);
        }

        return $this->redirect('quire_admin_user', ['id' => $user->id]);
    }

    public function edit(Request $request, string $id): Response
    {
        $this->assertAllowed();
        $user = $this->user($id);
        $values = ['display_name' => $user->displayName, 'email' => (string) $user->email, 'username' => $user->username, 'roles' => $user->roles];
        $self = $this->isSelf($user);
        // Nobody manages someone who can do things they can't
        $locked = $self ? null : $this->outranks($user);

        // Someone else's account, or one's own sent: confirmed first, so an open session isn't enough
        if (null === $locked && (!$self || $request->isMethod('POST'))) {
            $confirm = $this->confirm->required($request, $this->urls->generate('quire_admin_user', ['id' => $user->id]));

            if ($confirm instanceof RedirectResponse) {
                return $confirm;
            }
        }

        if (!$request->isMethod('POST')) {
            return $this->form($user, $values, [], locked: $locked);
        }

        if (null !== $locked) {
            throw new AccessDeniedHttpException($locked);
        }

        $this->assertToken($request);
        $values = $this->submitted($request) + $values;
        $password = $request->request->getString('password');

        // Roles the user has but the form doesn't offer, e.g. of a disabled extension, stay; so do those
        // the person signed in can't give or take away, and those with protected permissions.
        $assignable = array_keys($this->assignableRoles());
        $changeable = array_diff($assignable, array_keys($this->rolesBeyond($assignable)), array_keys($this->delegation->strictRoles($assignable)));
        $added = array_values(array_diff(array_intersect($values['roles'], $changeable), $user->roles));
        $removed = array_values(array_diff(array_intersect($user->roles, $changeable), $values['roles']));

        if ('' !== $password && !$self) {
            return $this->form($user, $values, ['password' => $this->translator->trans('Passwords aren\'t set for others: email them a link to choose a new one.', [], 'quire-admin')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $after = $this->writer->update(new UpdateUser($user->id)
                ->displayName($values['display_name'])
                ->email('' === trim($values['email']) ? null : $values['email'])
                ->username($values['username']));

            if ([] !== $added || [] !== $removed) {
                $this->actions->run('user.change_roles', ['user' => $user->id, 'add' => $added, 'remove' => $removed]);
            }

            if ('' !== $password) {
                $this->writer->changePassword($user->id, $password);
            }
        } catch (InvalidUserException $e) {
            return $this->form($user, $values, $e->violations, Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (ActionDeniedException $e) {
            // What a role gives, or the person may do, changed since
            return $this->form($user, $values, ['roles' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->flash($request, 'success', $this->translator->trans('Saved.', [], 'quire-admin'));

        // The owner of the old address learns of it, even when the new one is someone else's
        if (!$self && null !== $user->email && $after->email !== $user->email) {
            try {
                $this->mailer->sendEmailChanged($user, (string) $after->email, $this->currentUser->get());
            } catch (TransportExceptionInterface|\LogicException $e) {
                $this->flash($request, 'error', $this->translator->trans('{name} couldn\'t be told at their old address: {problem}', ['name' => $user->displayName, 'problem' => $e->getMessage()], 'quire-admin'));
            }
        }

        return $this->redirect('quire_admin_user', ['id' => $user->id]);
    }

    /**
     * Suspends or activates the user, or invites them again.
     */
    public function act(Request $request, string $id, string $action): RedirectResponse
    {
        $this->assertAllowed();
        $this->assertToken($request);
        $user = $this->user($id);
        $refusal = $this->isSelf($user) ? null : $this->outranks($user);

        if (null !== $refusal) {
            throw new AccessDeniedHttpException($refusal);
        }

        $confirm = $this->confirm->required($request, $this->urls->generate('quire_admin_user', ['id' => $user->id]));

        if ($confirm instanceof RedirectResponse) {
            return $confirm;
        }

        if ('invite' === $action) {
            null === $user->passwordHash ? $this->invite($request, $user) : $this->askForNewPassword($request, $user);

            return $this->back($request) ?? $this->redirect('quire_admin_user', ['id' => $user->id]);
        }

        if ($this->isSelf($user)) {
            throw new AccessDeniedHttpException($this->translator->trans('You can\'t suspend yourself. Ask another admin.', [], 'quire-admin'));
        }

        try {
            'suspend' === $action ? $this->writer->suspend($user->id) : $this->writer->activate($user->id);
            $this->flash($request, 'success', $this->translator->trans('suspend' === $action ? '{name} is suspended: they can\'t sign in.' : '{name} is active again.', ['name' => $user->displayName], 'quire-admin'));
        } catch (InvalidUserException $e) {
            $this->flash($request, 'error', implode(' ', $e->violations));
        }

        return $this->back($request) ?? $this->redirect('quire_admin_user', ['id' => $user->id]);
    }

    /**
     * Back to the page of the admin a form came from, e.g. the list.
     */
    private function back(Request $request): ?RedirectResponse
    {
        $back = $request->request->getString('back');
        $admin = rtrim($this->urls->generate('quire_admin_dashboard'), '/');

        return str_starts_with($back, $admin.'/') && !str_starts_with($back, '//') ? new RedirectResponse($back, Response::HTTP_SEE_OTHER) : null;
    }

    public function delete(Request $request, string $id): Response
    {
        $this->assertAllowed();
        $user = $this->user($id);

        if ($this->isSelf($user)) {
            throw new AccessDeniedHttpException($this->translator->trans('You can\'t delete yourself. Ask another admin.', [], 'quire-admin'));
        }

        $refusal = $this->outranks($user);

        if (null !== $refusal) {
            throw new AccessDeniedHttpException($refusal);
        }

        $confirm = $this->confirm->required($request, $this->urls->generate('quire_admin_user_delete', ['id' => $user->id]));

        if ($confirm instanceof RedirectResponse) {
            return $confirm;
        }

        $count = $this->writer->contentCount($user->id);
        $heirs = array_values(array_filter($this->users->search(limit: 200)['users'], static fn (User $other): bool => $other->id !== $user->id));
        $error = null;

        if ($request->isMethod('POST')) {
            $this->assertToken($request);
            $heir = $request->request->getString('reassign');

            try {
                $this->writer->delete($user->id, '' === $heir ? null : $heir);
                $this->flash($request, 'success', $this->translator->trans('Deleted {name}.', ['name' => $user->displayName], 'quire-admin'));

                return $this->redirect('quire_admin_users');
            } catch (InvalidUserException $e) {
                $error = implode(' ', $e->violations);
            } catch (UserNotFoundException) {
                $error = $this->translator->trans('Choose a user from the list.', [], 'quire-admin');
            }
        }

        return new Response($this->twig->render('@quire_admin/users/delete.html.twig', [
            'user' => $user,
            'content_count' => $count,
            'heirs' => $heirs,
            'error' => $error,
        ]), null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * @param array{display_name: string, email: string, username: string, roles: list<string>, password_mode?: string} $values
     * @param array<string, string>                                                                                     $errors
     */
    private function form(?User $user, array $values, array $errors, int $status = Response::HTTP_OK, ?string $locked = null): Response
    {
        $identities = $user instanceof User ? $this->users->identities($user->id) : [];
        $hostRoles = [];

        foreach ($identities as $identity) {
            if (CurrentUser::HOST_PROVIDER === $identity['provider'] && \is_array($identity['claims']['roles'] ?? null)) {
                $hostRoles = array_values(array_filter($identity['claims']['roles'], \is_string(...)));
            }
        }

        $roles = $this->ordinaryRoles();
        $timezone = $this->settings->getString('site.timezone');

        return new Response($this->twig->render('@quire_admin/users/form.html.twig', [
            'user' => $user,
            'values' => $values,
            'errors' => $errors,
            'roles' => $roles,
            'summaries' => array_map($this->abilities->summary(...), array_combine(array_keys($roles), array_keys($roles))),
            'role_labels' => $user instanceof User ? $this->roleLabels($user) : [],
            'protected' => $user instanceof User ? $this->protected->of($user) : [],
            'pending' => $user instanceof User && isset($this->invitations->pending([$user->id])[$user->id]),
            'added' => $user?->createdAt->setTimezone(new \DateTimeZone('' === $timezone ? 'UTC' : $timezone)),
            'host_roles' => $hostRoles,
            'identities' => $identities,
            'content_count' => $user instanceof User ? $this->writer->contentCount($user->id) : 0,
            'invitation_problem' => $this->invitations->unavailableReason(),
            'self' => $user instanceof User && $this->isSelf($user),
            'view_as_refusal' => $user instanceof User ? $this->viewAs->refusal($user) : null,
            'view_as_admin' => $user instanceof User && $this->access->for($user)->allows(AdminAccessListener::ABILITY),
            // Why the person can't manage them, or null; and the roles they can't give or take away
            'locked' => $locked,
            'roles_beyond' => array_keys($this->rolesBeyond(array_keys($this->assignableRoles()))),
            'roles_undeclared' => array_values(array_filter(array_keys($this->assignableRoles()), fn (string $role): bool => [] !== $this->permissions->undeclaredAbilitiesOf($role))),
            'roles_protected' => array_keys($this->delegation->strictRoles(array_keys($this->assignableRoles()))),
            'roles_givable' => $user instanceof User ? array_values(array_filter(array_keys($this->delegation->strictRoles(array_keys($this->assignableRoles()))), fn (string $role): bool => $this->grants->mayGiveRole($user, $role))) : [],
        ]), $status);
    }

    /**
     * @return array{display_name: string, email: string, username: string, roles: list<string>, password_mode: string}
     */
    private function submitted(Request $request): array
    {
        $roles = array_values(array_filter($request->request->all('roles'), \is_string(...)));

        return [
            'display_name' => trim($request->request->getString('display_name')),
            'email' => trim($request->request->getString('email')),
            'username' => trim($request->request->getString('username')),
            'roles' => array_values(array_intersect($roles, array_keys($this->assignableRoles()))),
            'password_mode' => \in_array($request->request->getString('password_mode'), ['invite', 'set', 'none'], true) ? $request->request->getString('password_mode') : 'none',
        ];
    }

    private function invite(Request $request, User $user): void
    {
        try {
            $this->invitations->invite($user, $this->currentUser->get());
            $this->flash($request, 'success', $this->translator->trans('Invited {name} by email to choose a password. The link works for seven days.', ['name' => $user->displayName], 'quire-admin'));
        } catch (InvalidUserException $e) {
            $this->flash($request, 'error', implode(' ', $e->violations));
        } catch (TransportExceptionInterface|\LogicException $e) {
            $this->flash($request, 'error', $this->translator->trans('The invitation couldn\'t be sent: {problem}', ['problem' => $e->getMessage()], 'quire-admin'));
        }
    }

    private function askForNewPassword(Request $request, User $user): void
    {
        try {
            $this->invitations->askForNewPassword($user, $this->currentUser->get());
            $this->flash($request, 'success', $this->translator->trans('Emailed {name} a link to choose a new password. It works for a day; until then, their password stays as it is.', ['name' => $user->displayName], 'quire-admin'));
        } catch (InvalidUserException $e) {
            $this->flash($request, 'error', implode(' ', $e->violations));
        } catch (TransportExceptionInterface|\LogicException $e) {
            $this->flash($request, 'error', $this->translator->trans('The link couldn\'t be sent: {problem}', ['problem' => $e->getMessage()], 'quire-admin'));
        }
    }

    /**
     * Why the person signed in may not manage the user, or null: they can do things the person can't.
     */
    private function outranks(User $user): ?string
    {
        $actor = $this->security->getUser();
        $beyond = $actor instanceof \Symfony\Component\Security\Core\User\UserInterface ? $this->delegation->beyond($actor, $user) : ['quire.admin.access'];

        return [] === $beyond ? null : $this->translator->trans('You can\'t manage {name}: they can do things you can\'t ({abilities}).', ['name' => $user->displayName, 'abilities' => $this->delegation->labels($beyond)], 'quire-admin');
    }

    /**
     * Of the roles, those the person signed in can't give, with what they lack.
     *
     * @param list<string> $roles
     *
     * @return array<string, list<string>>
     */
    private function rolesBeyond(array $roles): array
    {
        $actor = $this->security->getUser();

        return $actor instanceof \Symfony\Component\Security\Core\User\UserInterface ? $this->delegation->rolesBeyond($actor, $roles) : array_fill_keys($roles, ['quire.admin.access']);
    }

    /**
     * @param array<string, list<string>> $beyond
     */
    private function rolesRefusal(array $beyond): string
    {
        $role = (string) array_key_first($beyond);

        return $this->translator->trans('You can\'t give the role “{role}”: it can do things you can\'t ({abilities}).', ['role' => $this->assignableRoles()[$role] ?? $role, 'abilities' => $this->delegation->labels($beyond[$role])], 'quire-admin');
    }

    /**
     * Why nobody is added with these roles, or null: protected permissions are given to people already there.
     *
     * @param list<string> $roles
     */
    private function protectedRoles(array $roles): ?string
    {
        $strict = $this->delegation->strictRoles($roles);
        $role = array_key_first($strict);
        $undeclared = null === $role ? [] : $this->permissions->undeclaredAbilitiesOf($role);

        if ([] !== $undeclared) {
            return $this->translator->trans('“{role}” gives something that belongs to an extension that\'s disabled ({abilities}). Enable the extension first, then give, take away, copy or delete the role.', ['role' => $this->labels->role($role), 'abilities' => $this->delegation->labels($undeclared)], 'quire-admin');
        }

        return null === $role ? null : $this->translator->trans('Nobody starts with the role “{role}”: it has protected permissions ({abilities}). Add them without it, then give them the role on their page.', ['role' => $this->labels->role($role), 'abilities' => $this->delegation->labels($strict[$role])], 'quire-admin');
    }

    /**
     * The roles users can be given: all but "Everyone".
     *
     * @return array<string, string> Name => label
     */
    private function assignableRoles(): array
    {
        return array_diff_key($this->labels->roles(), [Role::GUEST => true]);
    }

    /**
     * The roles people are given as such: not those that only give one person a protected permission, which
     * read as that permission.
     *
     * @return array<string, string> Name => label
     */
    private function ordinaryRoles(): array
    {
        return array_filter($this->assignableRoles(), fn (string $role): bool => null === $this->grants->personalTo($role), \ARRAY_FILTER_USE_KEY);
    }

    /**
     * The person's roles as people read them, without the protected permissions they have on their own.
     *
     * @return list<string>
     */
    private function roleLabels(User $user): array
    {
        return array_values(array_intersect_key($this->ordinaryRoles(), array_flip($user->roles)));
    }

    /**
     * The roles that give a protected permission, those of single people included.
     *
     * @return list<string>
     */
    private function rolesWithProtected(): array
    {
        return array_values(array_filter(array_keys($this->assignableRoles()), fn (string $role): bool => [] !== $this->permissions->strictAbilitiesOf($role)));
    }

    private function isSelf(User $user): bool
    {
        return $this->currentUser->get()?->id === $user->id;
    }

    private function user(string $id): User
    {
        return $this->users->find($id) ?? throw new NotFoundHttpException(\sprintf('No user "%s".', $id));
    }

    private function assertAllowed(): void
    {
        if (!$this->security->isGranted(self::ABILITY)) {
            throw MissingAbilityException::of(self::ABILITY, $this->translator->trans('Managing users takes the right to do so.', [], 'quire-admin'));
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

    /**
     * @param array<string, string> $parameters
     */
    private function redirect(string $route, array $parameters = []): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate($route, $parameters), Response::HTTP_SEE_OTHER);
    }
}
