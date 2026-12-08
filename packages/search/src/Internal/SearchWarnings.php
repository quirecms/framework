<?php

declare(strict_types=1);

namespace Quire\Search\Internal;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Quire\Content\Type\ContentTypeDefinition;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Runtime\SiteWarningsInterface;

/**
 * What the site report says about search: groups naming types that aren't searchable, and an item whose
 * address is the search page's, which nobody can open.
 *
 * @internal
 */
final readonly class SearchWarnings implements SiteWarningsInterface
{
    public function __construct(
        private SearchGroups $groups,
        private Connection $connection,
        private ContentTypeRegistry $types,
    ) {
    }

    public function warnings(): array
    {
        $warnings = $this->groups->problems();
        // Types whose items sit at the top of the site, e.g. pages at "/{slug}"
        $top = array_keys(array_filter($this->types->all(), static fn (ContentTypeDefinition $type): bool => \in_array($type->permalink, ['/{slug}', '/{path}'], true)));
        $title = [] === $top ? false : $this->connection->fetchOne(
            "SELECT title FROM quire.content WHERE type IN (?) AND slug = 'search' AND parent_id IS NULL AND deleted_at IS NULL LIMIT 1",
            [$top],
            [ArrayParameterType::STRING],
        );

        if (\is_string($title)) {
            $warnings[] = \sprintf('“%s” has the address /search, which is the search page\'s: visitors get the search page. Change the item\'s address.', $title);
        }

        return $warnings;
    }
}
