<?php

declare(strict_types=1);

namespace Quire\Admin\Schema;

use Quire\Admin\Controller\SchemaController;
use Quire\Schema\Internal\AdminLayer;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Content types made in the admin that the build left out, and why, for the banner the admin shows on
 * every page to those who may change them.
 *
 * @internal
 */
final readonly class SchemaProblems
{
    /**
     * @param list<string> $problems
     */
    public function __construct(
        private Security $security,
        #[Autowire(param: AdminLayer::PROBLEMS_PARAMETER)]
        private array $problems,
    ) {
    }

    /**
     * @return list<string> Empty for people who may not change content types
     */
    public function forCurrentUser(): array
    {
        return [] !== $this->problems && $this->security->isGranted(SchemaController::ABILITY) ? $this->problems : [];
    }
}
