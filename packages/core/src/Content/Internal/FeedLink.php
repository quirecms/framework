<?php

declare(strict_types=1);

namespace Quire\Content\Internal;

use Quire\Content\Permalink\Permalinks;
use Quire\Content\Query\ContentPage;
use Quire\Content\Type\ContentTypeDefinition;
use Quire\Head\Head;
use Quire\Head\HeadContributorInterface;
use Quire\Http\Controller\ContentController;
use Quire\Http\SiteAddress;
use Quire\Permission\Internal\ContentAbilities;
use Quire\Permission\Permissions;
use Quire\User\Role;

/**
 * Points a listing's page to its Atom feed (`<link rel="alternate" type="application/atom+xml">`), when
 * everyone may read the listing: feed readers ask without signing in, so a link they can't follow would
 * only promise what isn't there.
 *
 * @internal
 */
final readonly class FeedLink implements HeadContributorInterface
{
    public function __construct(
        private Permalinks $permalinks,
        private Permissions $permissions,
        private SiteAddress $address,
    ) {
    }

    public function contribute(Head $head, array $context): void
    {
        $type = $context['type'] ?? null;

        // A listing's page: a type and a page of its items, no item of its own.
        if (!$type instanceof ContentTypeDefinition || !($context['page'] ?? null) instanceof ContentPage || isset($context['content'])) {
            return;
        }

        $listing = $this->permalinks->listingPath($type->id);

        if (null === $listing || !$this->permissions->allows([Role::GUEST], ContentAbilities::name($type->id, 'view'))) {
            return;
        }

        $head->link('alternate', ($this->address->configured() ?? '').rtrim($listing, '/').ContentController::FEED_SUFFIX, ['type' => 'application/atom+xml', 'title' => $type->pluralLabel], key: 'feed');
    }
}
