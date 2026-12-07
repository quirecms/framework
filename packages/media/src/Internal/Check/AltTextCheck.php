<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Check;

use Quire\Content\Check\ContentCheckInterface;
use Quire\Content\Check\Finding;
use Quire\Content\Content;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Media\FileField;

/**
 * Images in file fields have alt text, or are marked decorative ("alt" is then ""). An image whose value
 * has no "alt" at all was never described.
 *
 * @internal
 */
final readonly class AltTextCheck implements ContentCheckInterface
{
    public function __construct(
        private ContentTypeRegistry $types,
    ) {
    }

    public function check(Content $item): iterable
    {
        if (!$this->types->has($item->type)) {
            return;
        }

        foreach ($this->types->get($item->type)->fields as $name => $field) {
            $value = $item->fields[$name] ?? null;

            if ($field->implementation() instanceof FileField && \is_array($value) && isset($value['width']) && !\array_key_exists('alt', $value)) {
                yield new Finding(\sprintf('The image in “%s” has no alt text. Say what it shows, or mark it decorative.', $field->label ?? $name), 'fields.'.$name);
            }
        }
    }
}
