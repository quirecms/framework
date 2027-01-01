<?php

declare(strict_types=1);

namespace Quire\Admin\Site;

/**
 * The admin doesn't switch itself off: there would be nothing left to switch it on with. The command line
 * can, and the message says how, for whoever runs the site. Never with --purge, which would delete the
 * data of everything that needs Admin too.
 *
 * @internal
 */
final class AdminStaysOnException extends \RuntimeException
{
    /**
     * @param non-empty-list<string> $ids      Admin, and every enabled extension that needs it
     * @param list<string>           $required Those of them that the site requires, which the command refuses
     */
    public function __construct(array $ids, array $required)
    {
        parent::__construct(\sprintf('The admin doesn\'t switch itself off. The command line can: "bin/console quire:extension:disable %s".', implode(' ', $ids))
            .([] === $required ? '' : \sprintf(' The site requires %s ("extra.quire.requires" in its composer.json): remove %s from that list first.', implode(', ', array_map(static fn (string $id): string => '"'.$id.'"', $required)), 1 === \count($required) ? 'it' : 'them')));
    }
}
