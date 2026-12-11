<?php

declare(strict_types=1);

namespace Quire\Permission;

use Quire\Permission\Exception\MissingAbilityException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * What another user may do, decided as is_granted() decides for the signed-in one: their roles (the
 * host application's mapped too), the site's grants, and extensions' rules for a subject.
 *
 *     $access->for($kim)->allows('content.post.publish');
 *     $access->for($kim)->allows('content.post.edit', $item);
 *     $access->require('quire.settings.manage', 'Changing the site\'s settings takes the right to do so.');
 *
 * To know why, see {@see AccessExplainer}.
 *
 * @api
 */
final readonly class Access
{
    public function __construct(
        private Security $security,
    ) {
    }

    public function for(UserInterface $user): UserAccess
    {
        return new UserAccess($this->security, $user);
    }

    /**
     * Refuses the signed-in user unless they may do any of the abilities, with a 403 that names them.
     *
     * @param string|non-empty-list<string> $abilities
     *
     * @throws MissingAbilityException
     */
    public function require(string|array $abilities, string $message = '', mixed $subject = null): void
    {
        $abilities = \is_string($abilities) ? [$abilities] : $abilities;

        foreach ($abilities as $ability) {
            if ($this->security->isGranted($ability, $subject)) {
                return;
            }
        }

        throw new MissingAbilityException($abilities, $message);
    }
}
