<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

use Doctrine\DBAL\Connection;

/**
 * Names for files added to the library: the file's own, or "name (2).png" when another has it, so people can
 * tell them apart. Made for one addition, of one file or many: it reads the names like a file's once, and
 * remembers those it gave. Files added by two people at the same moment may still get the same name, which
 * harms nothing.
 *
 * @internal
 */
final class FreeNames
{
    /** The longest name it makes, as people may write one of 200 */
    private const int LONGEST = 200;

    /** @var array<string, true> Taken names, in lower case */
    private array $taken = [];

    /** @var array<string, int> The next number to try, by what comes before and after it */
    private array $next = [];

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function of(string $name): string
    {
        $extension = pathinfo($name, \PATHINFO_EXTENSION);
        $end = '' === $extension ? '' : '.'.$extension;
        // Room for " (1234567)"
        $stem = mb_substr($name, 0, min(mb_strlen($name) - mb_strlen($end), max(1, self::LONGEST - 10 - mb_strlen($end))));
        $like = mb_strtolower($stem."\0".$end);

        if (!isset($this->next[$like])) {
            $this->next[$like] = 2;

            foreach ($this->connection->fetchFirstColumn('SELECT name FROM quire.media_file WHERE name ILIKE ? OR name ILIKE ?', [addcslashes($name, '%_\\'), addcslashes($stem, '%_\\').' (%)'.addcslashes($end, '%_\\')]) as $taken) {
                $this->taken[\is_string($taken) ? mb_strtolower($taken) : ''] = true;
            }
        }

        $free = $name;

        while (isset($this->taken[mb_strtolower($free)])) {
            $free = $stem.' ('.$this->next[$like]++.')'.$end;
        }

        $this->taken[mb_strtolower($free)] = true;

        return $free;
    }
}
