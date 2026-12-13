<?php

declare(strict_types=1);

namespace Quire\Permission;

use Psr\Log\LoggerInterface;
use Quire\Audit\AuditEntry;
use Quire\Audit\AuditLog;
use Quire\Permission\Exception\InvalidRoleException;
use Quire\Permission\Exception\StrictGrantException;
use Quire\Permission\Internal\AccessLock;
use Quire\Permission\Internal\PersonalRoles;
use Quire\Settings\SettingAccess;
use Quire\Settings\Settings;
use Quire\User\CurrentUser;
use Quire\User\Exception\InvalidUserException;
use Quire\User\Mail\MailSetup;
use Quire\User\Mail\UserMailer;
use Quire\User\Role;
use Quire\User\Security\Confirmation;
use Quire\User\User;
use Quire\User\UserRepository;
use Quire\User\UserWriter;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Gives out and takes back protected permissions ("strict" abilities) for the person signed in: the only way
 * to do so outside the command line. It takes the right to, and their password at that moment, whenever they
 * last confirmed it's them. Giving also takes someone to tell: the site's security contact, which only the
 * command line sets, so an account taken over can't do it unseen.
 *
 * The change, its entry in the audit log and the emails are one transaction: without the entry, or when the
 * emails can't be queued, nothing is given. Taking back never waits for the emails.
 *
 * It doesn't cover what extensions' code, environment variables, a restored backup or the roles mapped from
 * the host application give.
 *
 * @internal
 */
final readonly class StrictGrants
{
    /** Gives out any protected permission, also one the person doesn't hold; only that: it's no right to use it */
    public const string ABILITY = 'quire.permissions.grant_strict';

    /** Whom to tell, set on the command line only */
    public const string CONTACT = 'quire.permissions.security_contact';

    public function __construct(
        private Permissions $permissions,
        private Delegation $delegation,
        private PersonalRoles $personal,
        private AccessLock $lock,
        private CurrentUser $current,
        private UserRepository $users,
        private UserWriter $writer,
        private Confirmation $confirmation,
        private Settings $settings,
        private MailSetup $mail,
        private UserMailer $mailer,
        private AuditLog $log,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * To everyone with the role, now and later.
     *
     * @throws StrictGrantException
     */
    public function give(string $ability, string $role, #[\SensitiveParameter] string $password): void
    {
        $check = function (User $actor) use ($ability, $role): void {
            $this->assertStrict($ability);
            $this->assertMayGive($actor, $ability);
            $this->assertRole($role);

            if (\in_array($role, $this->permissions->rolesWith($ability), true)) {
                throw new StrictGrantException(StrictGrantException::TARGET, 'The role has it already.');
            }
        };
        $this->giving($check, $password, function () use ($ability, $role): array {
            $this->permissions->grant($role, [$ability]);

            return [$this->roleEntry('role.strict_granted', $ability, $role)];
        }, [$ability], $role);
    }

    /**
     * @throws StrictGrantException
     */
    public function takeBack(string $ability, string $role, #[\SensitiveParameter] string $password): void
    {
        $check = function (User $actor) use ($ability, $role): void {
            $this->assertStrict($ability);
            $this->assertMayGive($actor, $ability);

            if (!\in_array($role, $this->permissions->rolesWith($ability), true)) {
                throw new StrictGrantException(StrictGrantException::TARGET, 'The role doesn\'t have it.');
            }
        };
        $this->takingBack($check, $password, function () use ($ability, $role): array {
            $this->permissions->revoke($role, [$ability]);

            return [$this->roleEntry('role.strict_revoked', $ability, $role)];
        }, [$ability], $role);
    }

    /**
     * To one person, oneself included: through a role that gives only this.
     *
     * @throws StrictGrantException
     */
    public function giveTo(User $person, string $ability, #[\SensitiveParameter] string $password): void
    {
        $role = $this->personal->nameFor($ability);
        $check = function (User $actor) use ($person, $ability): void {
            $this->assertStrict($ability);
            $this->assertMayGive($actor, $ability);

            if ($this->personal->has($this->active($person), $ability)) {
                throw new StrictGrantException(StrictGrantException::TARGET, 'They have it already.');
            }
        };
        $this->giving($check, $password, function () use ($person, $ability, $role): array {
            $new = !$this->permissions->hasRole($role);
            $this->personal->give($person, $ability);

            return [...$new ? [$this->roleEntry('role.strict_granted', $ability, $role)] : [], $this->personEntry($person, $role, 'added')];
        }, [$ability], $role, $person);
    }

    /**
     * @throws StrictGrantException
     */
    public function takeBackFrom(User $person, string $ability, #[\SensitiveParameter] string $password): void
    {
        $role = $this->personal->nameFor($ability);
        $check = function (User $actor) use ($person, $ability): void {
            $this->assertStrict($ability);
            $this->assertMayGive($actor, $ability);

            if (!$this->personal->has($this->person($person), $ability)) {
                throw new StrictGrantException(StrictGrantException::TARGET, 'They don\'t have it on their own: a role they have gives it.');
            }
        };
        $this->takingBack($check, $password, function () use ($person, $ability, $role): array {
            $this->personal->takeBack($person, $ability);

            return [
                $this->personEntry($person, $role, 'removed'),
                ...$this->permissions->hasRole($role) ? [] : [$this->roleEntry('role.strict_revoked', $ability, $role)],
            ];
        }, [$ability], $role, $person);
    }

    /**
     * Gives someone a role that has protected permissions, with all else it gives.
     *
     * @throws StrictGrantException
     */
    public function giveRole(User $person, string $role, #[\SensitiveParameter] string $password): void
    {
        $check = function (User $actor) use ($person, $role): void {
            $undeclared = $this->permissions->undeclaredAbilitiesOf($role);

            if ([] !== $undeclared) {
                throw new StrictGrantException(StrictGrantException::TARGET, \sprintf(SettingAccess::UNDECLARED_ROLE, $role, implode('", "', $undeclared)));
            }

            $this->assertMayGiveRole($actor, $person, $role);

            if ($this->active($person)->hasRole($role)) {
                throw new StrictGrantException(StrictGrantException::TARGET, 'They have the role already.');
            }
        };
        $this->giving($check, $password, function () use ($person, $role): array {
            $this->writer->changeRoles($person->id, [$role], []);

            return [$this->personEntry($person, $role, 'added')];
        }, [], $role, $person);
    }

    /**
     * @throws StrictGrantException
     */
    public function takeRoleBack(User $person, string $role, #[\SensitiveParameter] string $password): void
    {
        $check = function (User $actor) use ($person, $role): void {
            $this->assertMayGiveRole($actor, $person, $role);

            if (!$this->person($person)->hasRole($role)) {
                throw new StrictGrantException(StrictGrantException::TARGET, 'They don\'t have the role.');
            }
        };
        $this->takingBack($check, $password, function () use ($person, $role): array {
            $this->writer->changeRoles($person->id, [], [$role]);

            return [$this->personEntry($person, $role, 'removed')];
        }, [], $role, $person);
    }

    /**
     * Whom giving one tells besides its other givers, or null: then none can be given here.
     */
    public function contact(): ?string
    {
        $contact = $this->settings->get(self::CONTACT);

        return \is_string($contact) && '' !== $contact ? $contact : null;
    }

    /**
     * @param \Closure(User): void                         $check     Throws when the person may not, or it can't be done
     * @param \Closure(): list<\Closure(AuditEntry): bool> $change    Makes the change; returns the entries it must have
     * @param list<string>                                 $abilities
     *
     * @throws StrictGrantException
     */
    private function giving(\Closure $check, #[\SensitiveParameter] string $password, \Closure $change, array $abilities, string $role, ?User $person = null): void
    {
        $actor = $this->actor();
        $check($actor);

        $this->assertContact();

        if (!$this->mail->configured()) {
            throw new StrictGrantException(StrictGrantException::NO_MAIL, 'Nobody would be told: the site sends no emails (MAILER_DSN).');
        }

        $this->assertPassword($actor, $password);
        $this->locked($actor, $check, function () use ($change, $actor, $abilities, $role, $person): array {
            $expected = $change();
            // As it's stored now, and as the emails use it
            $this->assertContact();

            try {
                $this->tell($this->givers(), $actor, $abilities, $role, $person, given: true);
            } catch (TransportExceptionInterface|\LogicException $e) {
                throw new StrictGrantException(StrictGrantException::NOT_TOLD, 'The emails that tell of it couldn\'t be sent, so nothing was given: '.$e->getMessage(), $e);
            }

            return $expected;
        });
    }

    /**
     * @param \Closure(User): void                         $check
     * @param \Closure(): list<\Closure(AuditEntry): bool> $change
     * @param list<string>                                 $abilities
     *
     * @throws StrictGrantException
     */
    private function takingBack(\Closure $check, #[\SensitiveParameter] string $password, \Closure $change, array $abilities, string $role, ?User $person = null): void
    {
        $actor = $this->actor();
        $check($actor);
        $this->assertPassword($actor, $password);
        // Those who give out now: one of them may not any more
        $givers = $this->givers();
        $this->locked($actor, $check, $change);

        if (!$this->mail->configured()) {
            return;
        }

        try {
            $this->tell($givers + $this->givers(), $actor, $abilities, $role, $person, given: false);
        } catch (\Throwable $e) {
            // It's taken back and recorded by now, so whatever the emails' problem is, it doesn't undo or hide that
            $this->logger->error('Couldn\'t tell that a protected permission was taken back: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    /**
     * Checks again with what's stored now, changes it, and makes sure that it was recorded.
     *
     * @param \Closure(User): void                         $check
     * @param \Closure(): list<\Closure(AuditEntry): bool> $change
     */
    private function locked(User $actor, \Closure $check, \Closure $change): void
    {
        try {
            $this->lock->during(function () use ($actor, $check, $change): void {
                $now = $this->users->find($actor->id);

                if (!$now instanceof User || !$now->isActive()) {
                    throw $this->denied();
                }

                $check($now);
                // Only entries made from here on: an earlier one of the same request may say the same
                $earlier = array_map(static fn (AuditEntry $entry): string => $entry->id, $this->log->recordedNow());
                $expected = $change();
                $entries = array_filter($this->log->recordedNow(), static fn (AuditEntry $entry): bool => !\in_array($entry->id, $earlier, true));

                foreach ($expected as $matches) {
                    if (!array_any($entries, $matches)) {
                        throw new StrictGrantException(StrictGrantException::NOT_RECORDED, 'It couldn\'t be recorded in the audit log, so nothing was changed.');
                    }
                }
            }, static fn (string $reason): StrictGrantException => new StrictGrantException(StrictGrantException::LAST_GIVER, $reason));
        } catch (InvalidRoleException|InvalidUserException $e) {
            throw new StrictGrantException(StrictGrantException::TARGET, $e instanceof InvalidUserException ? implode(' ', $e->violations) : $e->getMessage(), $e);
        }
    }

    /**
     * Emails the security contact, always, and those who can give out protected permissions, but the person
     * who did it.
     *
     * @param array<string, User> $givers
     * @param list<string>        $abilities None for all the role has
     */
    private function tell(array $givers, User $actor, array $abilities, string $role, ?User $person, bool $given): void
    {
        $abilities = [] === $abilities ? $this->permissions->strictAbilitiesOf($role) : $abilities;
        $contact = $this->contact();
        $addresses = null === $contact ? [] : [mb_strtolower($contact) => $contact];

        foreach ($givers as $giver) {
            if ($giver->id !== $actor->id && null !== $giver->email) {
                $addresses[mb_strtolower($giver->email)] ??= $giver->email;
            }
        }

        $roles = array_values(array_unique(array_merge(...array_map($this->permissions->rolesWith(...), $abilities))));
        $own = $person instanceof User && 1 === \count($abilities) && $role === $this->personal->nameFor($abilities[0]);

        foreach ($addresses as $address) {
            $this->mailer->sendStrictGrant($address, $actor, $abilities, $own ? null : $role, $person, $this->users->countActive($roles), $this->lock->mappedFromHost($roles), $given);
        }
    }

    /**
     * @return array<string, User> The active users who can give out protected permissions, by ID
     */
    private function givers(): array
    {
        return $this->users->activeWith($this->permissions->rolesWith(self::ABILITY));
    }

    private function actor(): User
    {
        return $this->current->get() ?? throw $this->denied();
    }

    private function person(User $person): User
    {
        return $this->users->find($person->id) ?? throw new StrictGrantException(StrictGrantException::TARGET, 'They aren\'t a user any more.');
    }

    /**
     * Whom it's given to. It's taken back from someone suspended too: they'd have it again once they're active.
     */
    private function active(User $person): User
    {
        $now = $this->person($person);

        return $now->isActive() ? $now : throw new StrictGrantException(StrictGrantException::TARGET, 'They\'re suspended.');
    }

    private function assertStrict(string $ability): void
    {
        if (!$this->permissions->isStrict($ability)) {
            throw new StrictGrantException(StrictGrantException::TARGET, \sprintf('"%s" isn\'t a protected permission.', $ability));
        }
    }

    /**
     * Anyone can be a guest, and whoever registers is a member.
     */
    private function assertRole(string $role): void
    {
        if (\in_array($role, [Role::GUEST, Role::MEMBER], true) || !$this->permissions->hasRole($role)) {
            throw new StrictGrantException(StrictGrantException::TARGET, \sprintf('The role "%s" can\'t have protected permissions: choose one that people are given.', $role));
        }
    }

    /**
     * Whoever gives out protected permissions, or who holds this one and may change what roles and users do.
     */
    private function assertMayGive(User $actor, string $ability): void
    {
        if ([] !== $this->delegation->missing($actor, [self::ABILITY]) && [] !== $this->delegation->missing($actor, [$ability, 'quire.permissions.manage', 'quire.users.manage'])) {
            throw $this->denied();
        }
    }

    /**
     * As for any role: only someone who may manage the person, and holds what the role gives. Giving out
     * protected permissions stands in for holding those, not for the rest.
     */
    private function assertMayGiveRole(User $actor, User $person, string $role): void
    {
        $this->assertRole($role);
        $strict = $this->permissions->strictAbilitiesOf($role);

        if ([] === $strict) {
            throw new StrictGrantException(StrictGrantException::TARGET, 'The role has no protected permission.');
        }

        $missing = $this->delegation->rolesBeyond($actor, [$role])[$role] ?? [];

        if ([] === $this->delegation->missing($actor, [self::ABILITY])) {
            $missing = array_diff($missing, $strict);
        }

        if ([] !== $missing || [] !== $this->delegation->missing($actor, ['quire.users.manage']) || ($actor->id !== $person->id && [] !== $this->delegation->beyond($actor, $person))) {
            throw $this->denied();
        }
    }

    private function assertContact(): void
    {
        if (null === $this->contact()) {
            throw new StrictGrantException(StrictGrantException::NO_CONTACT, \sprintf('Nobody would be told: the site has no security contact. Whoever runs the site sets one with "bin/console quire:settings:set %s <email>".', self::CONTACT));
        }
    }

    private function assertPassword(User $actor, #[\SensitiveParameter] string $password): void
    {
        if (null === $actor->passwordHash) {
            throw new StrictGrantException(StrictGrantException::NO_PASSWORD, 'This takes your password, and you sign in without one. Whoever runs the site can do it with "bin/console quire:permissions:give".');
        }

        if (!$this->confirmation->confirm($password)) {
            throw new StrictGrantException(StrictGrantException::WRONG_PASSWORD, 'That isn\'t your password, or you tried too often: then wait a few minutes.');
        }
    }

    private function denied(): StrictGrantException
    {
        return new StrictGrantException(StrictGrantException::DENIED, 'Giving out and taking back protected permissions takes the right to do so.');
    }

    /**
     * @return \Closure(AuditEntry): bool
     */
    private function roleEntry(string $action, string $ability, string $role): \Closure
    {
        return static fn (AuditEntry $entry): bool => $action === $entry->action && 'role' === $entry->subjectType && $role === $entry->subjectId && $ability === ($entry->details['ability'] ?? null);
    }

    /**
     * @param 'added'|'removed' $how
     *
     * @return \Closure(AuditEntry): bool
     */
    private function personEntry(User $person, string $role, string $how): \Closure
    {
        return static fn (AuditEntry $entry): bool => 'user.strict_roles_changed' === $entry->action && $person->id === $entry->subjectId && [$role] === ($entry->details[$how] ?? null);
    }
}
