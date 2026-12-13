<?php

declare(strict_types=1);

namespace Quire\Permission\Console;

use Quire\Permission\Exception\InvalidRoleException;
use Quire\Permission\Internal\PersonalRoles;
use Quire\Permission\Permissions;
use Quire\User\User;
use Quire\User\UserRepository;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'quire:permissions:give',
    description: 'Give one person a protected permission, or take it back',
    help: <<<'HELP'
        Protected permissions, such as answering requests for personal data, belong to nobody until someone
        gives them. This gives one to a person, through a role of its own:

          <info>%command.full_name% ada quire.personal_data.manage</info>
          <info>%command.full_name% ada quire.personal_data.manage --take-back</info>

        Who may give them out in the admin has <info>quire.permissions.grant_strict</info>:

          <info>%command.full_name% ada quire.permissions.grant_strict</info>

        To give one to everyone with a role, use <info>quire:permissions:grant</info>.
        HELP,
)]
final readonly class GiveCommand
{
    public function __construct(
        private Permissions $permissions,
        private PersonalRoles $personal,
        private UserRepository $users,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The user\'s ID, email or username')]
        string $user,
        #[Argument(description: 'The protected permission, e.g. quire.personal_data.manage')]
        string $ability,
        #[Option(description: 'Take it back from them')]
        bool $takeBack = false,
    ): int {
        $found = $this->users->findByReference($user);

        if (!$found instanceof User) {
            $io->error(\sprintf('No user with the ID, email or username "%s".', $user));

            return Command::FAILURE;
        }

        if (!$this->permissions->isStrict($ability)) {
            $io->error($this->permissions->has($ability)
                ? \sprintf('"%s" isn\'t protected: give it to a role with "bin/console quire:permissions:grant".', $ability)
                : \sprintf('Unknown ability "%s". See "bin/console quire:permissions:list".', $ability));

            return Command::FAILURE;
        }

        if ($takeBack !== $found->hasRole($this->personal->nameFor($ability))) {
            $io->note(\sprintf($takeBack ? '%s doesn\'t have %s on their own.' : '%s has %s already.', $found->displayName, $ability));

            return Command::SUCCESS;
        }

        try {
            $role = $takeBack ? $this->personal->takeBack($found, $ability) : $this->personal->give($found, $ability);
        } catch (InvalidRoleException|\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf($takeBack ? '%s doesn\'t have %s any more (the role %s).' : '%s has %s now (the role %s).', $found->displayName, $ability, $role));

        return Command::SUCCESS;
    }
}
