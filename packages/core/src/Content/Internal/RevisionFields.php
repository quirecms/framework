<?php

declare(strict_types=1);

namespace Quire\Content\Internal;

use Quire\Content\Revision\Revision;
use Quire\Content\Type\ContentTypeDefinition;

/**
 * The fields a restored revision gives its item, for every path that restores one: into the item, into
 * changes that exist, or into new ones. Links to deleted items and files that were deleted since are left
 * out, so an old revision can always be restored.
 *
 * @internal
 */
final readonly class RevisionFields
{
    public function __construct(
        private Relations $relations,
        private ContentObjects $objects,
    ) {
    }

    /**
     * @param array<string, mixed> $current The item's fields now
     *
     * @return array<string, mixed>
     */
    public function toRestore(ContentTypeDefinition $type, array $current, Revision $revision): array
    {
        return array_diff_key($this->relations->fieldsToRestore($type, $current, $revision->fields), $this->gone($type, $revision));
    }

    /**
     * The fields of the revision whose file was deleted since, so they're empty when it's restored.
     *
     * @return array<string, string> Labels by field name
     */
    public function gone(ContentTypeDefinition $type, Revision $revision): array
    {
        $gone = [];

        foreach ($this->objects->released($type, $revision->id, $revision->fields) as $name) {
            $gone[$name] = $type->field($name)->label ?? $name;
        }

        return $gone;
    }
}
