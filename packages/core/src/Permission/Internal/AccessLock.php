<?php

declare(strict_types=1);

namespace Quire\Permission\Internal;

use Doctrine\DBAL\Connection;
use Quire\Permission\Permissions;
use Quire\Permission\StrictGrants;
use Quire\Settings\Settings;
use Quire\User\CurrentUser;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * One change at a time to who may do what: the roles' abilities, the site's roles, and the users' roles.
 * The first two are kept whole in settings, so a change made from values read earlier would undo what
 * someone changed meanwhile.
 *
 * Take it before locking any row, e.g. of users: two changes that take them the other way round would wait
 * for each other.
 *
 * @internal
 */
final class AccessLock
{
    /** The settings written only while holding it */
    private const array SETTINGS = [Permissions::SETTING, Permissions::ROLES_SETTING];

    private const string LAST_GIVER = 'Nobody could give out protected permissions any more: the last active person who can would lose that. Let someone else give them out first, with "bin/console quire:permissions:give".';

    private int $depth = 0;

    /**
     * @param \Closure(): Permissions $permissions
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly Settings $settings,
        #[AutowireServiceClosure(Permissions::class)]
        private readonly \Closure $permissions,
        /** @var array{roles: array<string, list<string>>}|null */
        #[Autowire(param: CurrentUser::HOST_PARAMETER)]
        private readonly ?array $host = null,
    ) {
    }

    public static function guards(string $setting): bool
    {
        return \in_array($setting, self::SETTINGS, true);
    }

    /**
     * Runs the change in a transaction, after others' have ended, with the settings and permissions read
     * again. Held until the outermost transaction ends; it may be held again inside the change.
     *
     * Refuses a change after which no active user could give out protected permissions, when one can now.
     *
     * @template T
     *
     * @param \Closure(): T                       $change
     * @param (\Closure(string): \Throwable)|null $refusal Makes the exception that refuses it, from why
     *
     * @return T
     */
    public function during(\Closure $change, ?\Closure $refusal = null): mixed
    {
        $outermost = 0 === $this->depth++;

        try {
            return $this->connection->transactional(function () use ($change, $refusal, $outermost): mixed {
                $this->connection->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('quire.access', 0))");
                $this->readAgain();
                $guarded = $outermost && $this->someoneGives();
                $result = $change();

                if ($guarded && !$this->someoneGives()) {
                    throw $refusal instanceof \Closure ? $refusal(self::LAST_GIVER) : new \InvalidArgumentException(self::LAST_GIVER);
                }

                return $result;
            });
        } catch (\Throwable $e) {
            // What was read since may have been rolled back
            $this->readAgain();

            throw $e;
        } finally {
            --$this->depth;
        }
    }

    /**
     * Whether users of the host application get any of the roles. Who they are isn't known here.
     *
     * @param list<string> $roles
     */
    public function mappedFromHost(array $roles): bool
    {
        return [] !== array_intersect($roles, array_merge(...array_values($this->host['roles'] ?? [])));
    }

    private function readAgain(): void
    {
        $this->settings->reset();
        ($this->permissions)()->reset();
    }

    /**
     * Whether an active user can give out protected permissions. The host application's users count when
     * their roles can: they're mapped in on every request, and not known here.
     */
    private function someoneGives(): bool
    {
        $roles = ($this->permissions)()->rolesWith(StrictGrants::ABILITY);

        if ([] === $roles) {
            return false;
        }

        return $this->mappedFromHost($roles)
            || false !== $this->connection->fetchOne("SELECT 1 FROM quire.app_user WHERE status = 'active' AND roles && ?::text[] LIMIT 1", ['{'.implode(',', $roles).'}']);
    }
}
