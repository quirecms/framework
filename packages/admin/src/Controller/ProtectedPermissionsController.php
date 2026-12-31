<?php

declare(strict_types=1);

namespace Quire\Admin\Controller;

use Quire\Action\CommandLine;
use Quire\Admin\Audit\AsCommandListener;
use Quire\Admin\Permission\ProtectedPermissions;
use Quire\Admin\Security\OwnRolesChanged;
use Quire\Permission\Exception\MissingAbilityException;
use Quire\Permission\Exception\StrictGrantException;
use Quire\Permission\Permissions;
use Quire\Permission\StrictGrants;
use Quire\Translation\Labels;
use Quire\User\CurrentUser;
use Quire\User\User;
use Quire\User\UserRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Giving out and taking back protected permissions: to oneself, to one other person, to a role, or with a
 * role that has some. Each takes the password at that moment, and everything else {@see StrictGrants}
 * asks. The forms are pages; with JavaScript they open in a dialog (the "protected" controller).
 *
 * @internal
 */
final readonly class ProtectedPermissionsController
{
    private const string CSRF_TOKEN = 'quire_admin_protected';

    public function __construct(
        private StrictGrants $grants,
        private ProtectedPermissions $protected,
        private Permissions $permissions,
        private UserRepository $users,
        private CurrentUser $current,
        private Labels $labels,
        private UrlGeneratorInterface $urls,
        private CsrfTokenManagerInterface $csrf,
        private TranslatorInterface $translator,
        private Environment $twig,
        private OwnRolesChanged $ownRoles,
    ) {
    }

    /**
     * Who has it and who can give it; after a change, what it did.
     */
    public function __invoke(Request $request, string $ability): Response
    {
        $this->assertMayGive($ability);

        return new Response($this->twig->render('@quire_admin/protected/show.html.twig', [
            'facts' => $this->protected->facts($ability),
            'done' => $this->done($request, $ability),
            'back' => $this->back($request->query->getString('back')),
        ]));
    }

    public function give(Request $request, string $ability): Response
    {
        $this->assertMayGive($ability);
        $values = [
            'to' => $request->request->getString('to'),
            'person' => trim($request->request->getString('person')),
            'role' => $request->request->getString('role'),
        ];
        $back = $this->back($request->isMethod('POST') ? $request->request->getString('back') : $request->query->getString('back'));
        $errors = [];
        $shown = null;

        if ($request->isMethod('POST')) {
            $this->assertToken($request);
            $target = $this->target($ability, $values, $errors);
            $password = '';

            if ('person' === $values['to'] && $target instanceof User && !isset($errors['person'])) {
                $shown = $target;
            }

            // A slip in the name can match someone else: it's given only to a person they've seen the name of
            if ($shown instanceof User && $shown->id !== $request->request->getString('shown')) {
                $errors['password'] = $this->translator->trans('Check that this is the right person, then enter your password.', [], 'quire-admin');
            } else {
                $password = $this->password($request, $errors);
            }

            if ([] === $errors && null !== $target) {
                try {
                    if ($target instanceof User) {
                        $this->grants->giveTo($target, $ability, $password);
                        $request->attributes->set(AsCommandListener::ATTRIBUTE, CommandLine::of('quire:permissions:give', [$target->username, $ability]));
                    } else {
                        $this->grants->give($ability, $target, $password);
                    }

                    $this->ownRoles->staySignedIn($request);

                    return $this->redirect('quire_admin_protected', ['ability' => $ability, 'done' => 'given', $target instanceof User ? 'user' : 'role' => $target instanceof User ? $target->id : $target, 'back' => $back]);
                } catch (StrictGrantException $e) {
                    $errors = $this->errors($e);
                }
            }
        }

        $facts = $this->protected->facts($ability);

        return $this->form('give', [
            'facts' => $facts,
            'roles' => $this->protected->rolesFor($ability),
            'has_it' => array_any($facts['people'], static fn (array $person): bool => $person['self']),
            'me' => $this->current->get()?->displayName,
            'shown' => $shown,
            'values' => '' === $values['role'] ? [...$values, 'role' => $request->query->getString('role')] : $values,
            'back' => $back,
        ], $errors);
    }

    /**
     * Who a username or email belongs to, to show before it's given: the name and username only, since giving
     * these out doesn't take the right to see people. By POST, so that no email ends up in a server's logs.
     */
    public function person(Request $request, string $ability): JsonResponse
    {
        $this->assertMayGive($ability);
        $this->assertToken($request);
        $reference = trim($request->request->getString('person'));
        $person = '' === $reference ? null : $this->users->findByReference($reference);

        return new JsonResponse(['person' => $person instanceof User && $person->isActive()
            ? ['id' => $person->id, 'name' => $person->displayName, 'username' => $person->username]
            : null], headers: ['Cache-Control' => 'no-store']);
    }

    public function takeBack(Request $request, string $ability): Response
    {
        $this->assertMayGive($ability);
        $person = '' === $request->query->getString('user') ? null : $this->user($request->query->getString('user'));
        $role = $request->query->getString('role');
        $holders = $this->grants->holders($ability);

        if ($person instanceof User ? !array_any($holders['people'], static fn (User $user): bool => $user->id === $person->id) : !\in_array($role, $holders['roles'], true)) {
            // Taken back meanwhile, or never given
            return $this->redirect('quire_admin_protected', ['ability' => $ability]);
        }

        $errors = [];

        if ($request->isMethod('POST')) {
            $this->assertToken($request);
            $password = $this->password($request, $errors);

            if ([] === $errors) {
                try {
                    if ($person instanceof User) {
                        $this->grants->takeBackFrom($person, $ability, $password);
                        $request->attributes->set(AsCommandListener::ATTRIBUTE, CommandLine::of('quire:permissions:give', [$person->username, $ability], ['take-back' => true]));
                    } else {
                        $this->grants->takeBack($ability, $role, $password);
                    }

                    $this->ownRoles->staySignedIn($request);

                    // Whoever took their own right to give them out can't open its page any more
                    return $this->grants->mayGive($ability)
                        ? $this->redirect('quire_admin_protected', ['ability' => $ability, 'done' => 'taken', $person instanceof User ? 'user' : 'role' => $person instanceof User ? $person->id : $role])
                        : $this->redirect('quire_admin_dashboard');
                } catch (StrictGrantException $e) {
                    $errors = $this->errors($e);
                }
            }
        }

        return $this->form('take-back', [
            'facts' => $this->protected->facts($ability),
            'person' => $person,
            'self' => $person instanceof User && $this->isSelf($person),
            'through' => $person instanceof User ? $this->protected->through($person, $ability) : [],
            'role' => $person instanceof User ? null : ['name' => $role, 'label' => $this->labels->role($role), 'users' => $this->users->countActive([$role])],
        ], $errors);
    }

    /**
     * Gives someone a role that has protected permissions, or takes it from them.
     */
    public function role(Request $request, string $id, string $role, string $action): Response
    {
        $person = $this->user($id);
        $give = 'give' === $action;

        // The permission itself, when the role only gives people that one: it may not be there yet
        $ability = $this->grants->abilityFor($role);

        if (null === $ability ? !$this->grants->mayGiveRole($person, $role) : !$this->grants->mayGive($ability)) {
            throw MissingAbilityException::of(StrictGrants::ABILITY, $this->translator->trans('Giving out protected permissions takes the right to do so.', [], 'quire-admin'));
        }

        if ($give === ($person->hasRole($role) && $this->permissions->hasRole($role)) || ($give && [] !== $this->permissions->undeclaredAbilitiesOf($role))) {
            return $this->redirect('quire_admin_user', ['id' => $id]);
        }

        $errors = [];
        $label = null === $ability ? $this->labels->role($role) : $this->labels->abilityName($ability);
        // Taken back, they may have it all the same
        $through = null === $ability || $give ? [] : $this->protected->through($person, $ability);

        if ($request->isMethod('POST')) {
            $this->assertToken($request);
            $password = $this->password($request, $errors);

            if ([] === $errors) {
                try {
                    match (true) {
                        null !== $ability && $give => $this->grants->giveTo($person, $ability, $password),
                        null !== $ability => $this->grants->takeBackFrom($person, $ability, $password),
                        $give => $this->grants->giveRole($person, $role, $password),
                        default => $this->grants->takeRoleBack($person, $role, $password),
                    };
                    if (null !== $ability) {
                        $request->attributes->set(AsCommandListener::ATTRIBUTE, CommandLine::of('quire:permissions:give', [$person->username, $ability], $give ? [] : ['take-back' => true]));
                    }

                    $this->ownRoles->staySignedIn($request);
                    $session = $request->getSession();
                    \assert($session instanceof FlashBagAwareSessionInterface);
                    $session->getFlashBag()->add('success', $this->translator->trans(match (true) {
                        null === $ability => $give ? 'Done: {name} has the role “{role}” now. An email about it went to {contact}.' : 'Done: {name} doesn\'t have the role “{role}” any more.',
                        $give => 'Done: {name} has “{role}” now. An email about it went to {contact}.',
                        [] !== $through => '{count, plural, one {Done: taken back. {name} still has “{role}” through the role {roles}.} other {Done: taken back. {name} still has “{role}” through the roles {roles}.}}',
                        default => 'Done: {name} doesn\'t have “{role}” any more.',
                    }, ['name' => $person->displayName, 'role' => $label, 'contact' => (string) $this->grants->contact(), 'count' => \count($through), 'roles' => implode(', ', $through)], 'quire-admin'));

                    return $this->redirect('quire_admin_user', ['id' => $id]);
                } catch (StrictGrantException $e) {
                    $errors = $this->errors($e);
                }
            }
        }

        return $this->form('role', [
            'person' => $person,
            'self' => $this->isSelf($person),
            'role' => ['name' => $role, 'label' => $label],
            'give' => $give,
            'personal' => null !== $ability,
            'through' => $through,
            'abilities' => array_map(fn (string $name): array => ['label' => $this->labels->abilityName($name), 'description' => $this->protected->description($name), 'why' => $this->labels->abilityWhy($name)], null === $ability ? $this->permissions->strictAbilitiesOf($role) : [$ability]),
            'unavailable' => $this->grants->unavailable(),
            'contact' => $this->grants->contact(),
        ], $errors);
    }

    /**
     * Who gets it, or null with why not.
     *
     * @param array{to: string, person: string, role: string} $values
     * @param array<string, string>                           $errors
     */
    private function target(string $ability, array $values, array &$errors): User|string|null
    {
        $target = match ($values['to']) {
            'me' => $this->current->get(),
            'person' => '' === $values['person'] ? null : $this->users->findByReference($values['person']),
            'role' => \in_array($values['role'], $this->grants->rolesFor($ability), true) ? $values['role'] : null,
            default => null,
        };

        if (null === $target) {
            $errors[\in_array($values['to'], ['person', 'role'], true) ? $values['to'] : 'to'] = match (true) {
                'person' === $values['to'] && '' !== $values['person'] => $this->translator->trans('No user with the username or email “{user}”.', ['user' => $values['person']], 'quire-admin'),
                'person' === $values['to'] => $this->translator->trans('Choose the person.', [], 'quire-admin'),
                'role' === $values['to'] => $this->translator->trans('Choose the role.', [], 'quire-admin'),
                default => $this->translator->trans('Choose who gets it.', [], 'quire-admin'),
            };

            return null;
        }

        if ($target instanceof User) {
            $field = 'me' === $values['to'] ? 'to' : 'person';

            if (!$target->isActive()) {
                $errors[$field] = $this->translator->trans('{name} is suspended, so they can\'t be given it.', ['name' => $target->displayName], 'quire-admin');
            } elseif (array_any($this->grants->holders($ability)['people'], static fn (User $user): bool => $user->id === $target->id)) {
                $errors[$field] = $this->isSelf($target) ? $this->translator->trans('You have it already.', [], 'quire-admin') : $this->translator->trans('{name} has it already.', ['name' => $target->displayName], 'quire-admin');
            }
        }

        return $target;
    }

    /**
     * @param array<string, string> $errors
     */
    private function password(Request $request, array &$errors): string
    {
        $password = $request->request->getString('password');

        if ('' === $password) {
            $errors['password'] = $this->translator->trans('Enter your password.', [], 'quire-admin');
        }

        return $password;
    }

    /**
     * What to say of a refusal, by the field it's about: "" for none.
     *
     * @return array<string, string>
     */
    private function errors(StrictGrantException $refusal): array
    {
        [$field, $message] = match ($refusal->reason) {
            StrictGrantException::WRONG_PASSWORD => ['password', 'That isn\'t your password, or there were too many tries: wait a few minutes.'],
            StrictGrantException::DENIED => ['', 'Giving out protected permissions takes the right to do so.'],
            StrictGrantException::LAST_GIVER => ['', 'Nobody could give out protected permissions any more. Give “{permission}” to someone else first.'],
            StrictGrantException::NO_CONTACT => ['', 'Protected permissions can\'t be given here yet: no security contact is set.'],
            StrictGrantException::NO_MAIL => ['', 'Protected permissions can\'t be given here yet: the site sends no emails.'],
            StrictGrantException::NO_PASSWORD => ['', 'You sign in without a password, so this is done on the site\'s command line.'],
            StrictGrantException::NOT_RECORDED => ['', 'It couldn\'t be recorded in the activity, so nothing changed. Whoever runs the site finds why in its logs.'],
            StrictGrantException::NOT_TOLD => ['', 'The email about it couldn\'t be sent, so nothing was given. Whoever runs the site finds why in its logs.'],
            default => ['', 'Nothing changed: someone else changed who has it meanwhile, or they can\'t have it.'],
        };

        return [$field => $this->translator->trans($message, ['permission' => $this->labels->abilityName(StrictGrants::ABILITY)], 'quire-admin')];
    }

    /**
     * What the address says was done, as long as it's still so.
     *
     * @return array{given: bool, name: string, self: bool, role: bool, users: int, user_id: ?string, through: list<string>}|null
     */
    private function done(Request $request, string $ability): ?array
    {
        $given = 'given' === $request->query->getString('done');
        $id = $request->query->getString('user');
        $role = $request->query->getString('role');

        if (!$given && 'taken' !== $request->query->getString('done')) {
            return null;
        }

        $holders = $this->grants->holders($ability);
        $user = '' === $id ? null : $this->users->find($id);

        if ($user instanceof User) {
            return $given === array_any($holders['people'], static fn (User $holder): bool => $holder->id === $user->id)
                ? ['given' => $given, 'name' => $user->displayName, 'self' => $this->isSelf($user), 'role' => false, 'users' => 1, 'user_id' => $user->id, 'through' => $given ? [] : $this->protected->through($user, $ability)]
                : null;
        }

        return $this->permissions->hasRole($role) && $given === \in_array($role, $holders['roles'], true)
            ? ['given' => $given, 'name' => $this->labels->role($role), 'self' => false, 'role' => true, 'users' => $this->users->countActive([$role]), 'user_id' => null, 'through' => []]
            : null;
    }

    /**
     * @param array<string, mixed>  $variables
     * @param array<string, string> $errors
     */
    private function form(string $form, array $variables, array $errors): Response
    {
        return new Response($this->twig->render('@quire_admin/protected/'.$form.'.html.twig', [...$variables, 'errors' => $errors]), [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    private function assertMayGive(string $ability): void
    {
        if (!$this->permissions->isStrict($ability)) {
            throw new NotFoundHttpException(\sprintf('No protected permission "%s".', $ability));
        }

        if (!$this->grants->mayGive($ability)) {
            throw MissingAbilityException::of(StrictGrants::ABILITY, $this->translator->trans('Giving out protected permissions takes the right to do so.', [], 'quire-admin'));
        }
    }

    private function assertToken(Request $request): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form expired. Reload the page and try again.');
        }
    }

    private function user(string $id): User
    {
        return $this->users->find($id) ?? throw new NotFoundHttpException(\sprintf('No user "%s".', $id));
    }

    private function isSelf(User $user): bool
    {
        return $this->current->get()?->id === $user->id;
    }

    /**
     * The admin page they came from, which needs it, or null.
     */
    private function back(string $back): ?string
    {
        $admin = rtrim($this->urls->generate('quire_admin_dashboard'), '/');

        return str_starts_with($back, $admin.'/') && !str_contains($back, '\\') ? $back : null;
    }

    /**
     * @param array<string, string|null> $parameters
     */
    private function redirect(string $route, array $parameters = []): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate($route, $parameters), Response::HTTP_SEE_OTHER);
    }
}
