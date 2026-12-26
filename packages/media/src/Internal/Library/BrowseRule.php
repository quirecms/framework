<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

use Quire\Content\Type\ContentTypeRegistry;
use Quire\Permission\AbilityRuleInterface;
use Quire\Permission\Access;
use Symfony\Component\DependencyInjection\Attribute\Lazy;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Whoever may edit some content may browse the library and use its files, whatever their role is called.
 *
 * @internal
 */
final readonly class BrowseRule implements AbilityRuleInterface
{
    public const string ABILITY = 'quire-media.library.browse';

    public function __construct(
        private ContentTypeRegistry $types,
        #[Lazy]
        private Access $access,
    ) {
    }

    public function decide(string $ability, ?UserInterface $user, mixed $subject): ?bool
    {
        if (self::ABILITY !== $ability || !$user instanceof UserInterface) {
            return null;
        }

        $access = $this->access->for($user);

        foreach ($this->types->all() as $type) {
            if ($access->allows(\sprintf('content.%s.edit_own', $type->id)) || $access->allows(\sprintf('content.%s.edit_any', $type->id))) {
                return true;
            }
        }

        // Those who are given it, or manage the library, by their role
        return $access->allows(Library::ABILITY) ? true : null;
    }
}
