<?php

declare(strict_types=1);

namespace Quire\User\Action;

use Quire\Action\ActionDefinition;
use Quire\Action\ActionInterface;
use Quire\Action\Arguments;
use Quire\Action\CommandLine;
use Quire\Action\Exception\ActionDeniedException;
use Quire\Action\Internal\Access;
use Quire\Action\Parameter;
use Quire\Action\ParameterType;
use Quire\Permission\Internal\AccessLock;
use Quire\User\Exception\InvalidUserException;
use Quire\User\Exception\UserNotFoundException;
use Quire\User\User;
use Quire\User\UserRepository;
use Quire\User\UserWriter;

/**
 * "user.change_roles": add roles to a user, and take roles from them.
 *
 * @internal
 */
final readonly class ChangeRoles implements ActionInterface
{
    public function __construct(
        private UserRepository $users,
        private UserWriter $writer,
        private Access $access,
        private AccessLock $lock,
    ) {
    }

    public function definition(): ActionDefinition
    {
        return new ActionDefinition('Change a user\'s roles', [
            new Parameter('user', ParameterType::User, 'User'),
            new Parameter('add', ParameterType::Role, 'Roles to add', required: false, multiple: true),
            new Parameter('remove', ParameterType::Role, 'Roles to remove', required: false, multiple: true),
        ], command: 'quire:user:role');
    }

    public function denied(Arguments $arguments): ?string
    {
        $target = $this->users->findByReference($arguments->string('user'));

        // Taking a role away is giving it back's other side: only roles one could give
        return $this->access->denied(Access::USERS)
            ?? ($target instanceof User ? $this->access->mayManage($target) : null)
            ?? $this->access->mayGiveRoles([...$arguments->strings('add'), ...$arguments->strings('remove')])
            ?? $this->access->unconfirmed();
    }

    public function run(Arguments $arguments): User
    {
        return $this->lock->during(function () use ($arguments): User {
            // A role may give more by now than when it was asked
            $denied = $this->denied($arguments);

            if (null !== $denied) {
                throw new ActionDeniedException('user.change_roles', $denied);
            }

            return $this->writer->changeRoles($this->user($arguments->string('user'))->id, $arguments->strings('add'), $arguments->strings('remove'));
        }, static fn (string $reason): InvalidUserException => InvalidUserException::single('roles', $reason));
    }

    public function commandLine(Arguments $arguments): string
    {
        return CommandLine::of('quire:user:role', [$arguments->string('user')]).CommandLine::repeated('add', $arguments->strings('add')).CommandLine::repeated('remove', $arguments->strings('remove'));
    }

    private function user(string $reference): User
    {
        return $this->users->findByReference($reference) ?? throw UserNotFoundException::for($reference);
    }
}
