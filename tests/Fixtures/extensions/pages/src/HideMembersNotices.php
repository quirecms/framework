<?php

declare(strict_types=1);

namespace Quire\Fixtures\Pages;

use Quire\Content\Query\ContentQuery;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * A visibility rule that depends on who's signed in: notices for members only show to signed-in users.
 */
final readonly class HideMembersNotices
{
    public function __construct(
        private TokenStorageInterface $tokens,
    ) {
    }

    public function __invoke(ContentQuery $query): ContentQuery
    {
        return null === $this->tokens->getToken()?->getUser() ? $query->where('fields.audience', '!=', 'members') : $query;
    }
}
