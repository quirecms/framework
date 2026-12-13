<?php

declare(strict_types=1);

namespace Quire\Permission\Internal;

use Doctrine\DBAL\Connection;
use Quire\Settings\Settings;

/**
 * One change at a time to who may do what: the roles' abilities and the site's roles. They're kept whole in
 * two settings, so a change made from values read earlier would undo what someone changed meanwhile.
 *
 * @internal
 */
final readonly class AccessLock
{
    public function __construct(
        private Connection $connection,
        private Settings $settings,
    ) {
    }

    /**
     * Runs the change in a transaction, after others' have ended, with the settings read again. Held until
     * the outermost transaction ends; it may be held again inside the change.
     *
     * @template T
     *
     * @param \Closure(): T $change
     *
     * @return T
     */
    public function during(\Closure $change): mixed
    {
        try {
            return $this->connection->transactional(function () use ($change): mixed {
                $this->connection->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('quire.access', 0))");
                $this->settings->reset();

                return $change();
            });
        } catch (\Throwable $e) {
            // What was read since may have been rolled back
            $this->settings->reset();

            throw $e;
        }
    }
}
