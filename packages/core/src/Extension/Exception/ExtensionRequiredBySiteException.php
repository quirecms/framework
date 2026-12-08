<?php

declare(strict_types=1);

namespace Quire\Extension\Exception;

/**
 * An extension can't be disabled: the site requires it ("extra.quire.requires" of its composer.json).
 *
 * @api
 */
final class ExtensionRequiredBySiteException extends \RuntimeException
{
    /**
     * @param list<string> $ids
     */
    public function __construct(public readonly array $ids)
    {
        parent::__construct(\sprintf(
            'The site requires %s ("extra.quire.requires" in its composer.json), so %s can\'t be disabled. Remove %s from that list first.',
            implode(', ', array_map(static fn (string $id): string => '"'.$id.'"', $ids)),
            1 === \count($ids) ? 'it' : 'they',
            1 === \count($ids) ? 'it' : 'them',
        ));
    }
}
