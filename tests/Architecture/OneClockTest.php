<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Quire reads the time from one clock, Psr\Clock\ClockInterface: what is stored, shown, or compared with
 * what is stored never comes from the system's time directly, so a test (and the browser suite) can set it,
 * and PHP and the database never disagree about what "now" is.
 *
 * So, in the packages' code: no DateTime made from the current time ("now", nothing, or a relative time
 * such as "-2 minutes" or "today"), no time(), date() or strtotime() reading it, and no time of the
 * database's (now(), statement_timestamp() and the others) in SQL; in templates, quire_now() instead of
 * "now". A date that is parsed is absolute: a literal, a timestamp ("@…"), or a string through
 * Quire\Clock\Instant::parse(), which refuses a relative one.
 */
final class OneClockTest extends TestCase
{
    /** Files that read the system's time, or parse a date, on purpose: on how many lines, and why */
    private const array PROCESS_TIME = [
        // How long a build, a worker or a refresh has run: real seconds, compared with file times
        'packages/core/src/Runtime/StaleBuildDetector.php' => [1, 'compares with the modification times of files'],
        'packages/core/src/Runtime/BackgroundRefresher.php' => [1, 'measures real seconds between refreshes'],
        'packages/core/src/Jobs/Internal/WorkerListener.php' => [1, 'measures how long the worker process has run'],
        // Times written for tools outside Quire, which read them as the system's
        'packages/core/src/Backup/Internal/TarWriter.php' => [2, 'file times in the archive, as tar reads them'],
        'packages/core/src/Database/MigrationStorage.php' => [2, 'when a migration ran, for Doctrine Migrations'],
        'packages/core/src/Maker/ExtensionSkeleton.php' => [1, 'a new migration\'s name, which must sort after the others'],
        'packages/core/src/Http/ErrorReference.php' => [1, 'the time of the log line it matches, which the logger stamps'],
        // Checks that what it parses says when, before parsing it
        'packages/core/src/Clock/Instant.php' => [2, 'refuses a relative date before parsing one'],
    ];

    /** SQL functions that give the database's time, in any string */
    private const string SQL_FUNCTION = '/\b(?:now|statement_timestamp|clock_timestamp|transaction_timestamp|timeofday)\s*\(\s*\)/i';

    /** SQL keywords that do, in a string with SQL in it */
    private const string SQL_KEYWORD = '/\b(?:current_timestamp|current_date|current_time|localtimestamp|localtime)\b/i';

    public function testCodeReadsTheTimeOnlyFromTheClock(): void
    {
        $root = \dirname(__DIR__, 2);
        $found = [];
        $exempt = array_map(static fn (array $why): int => 0, self::PROCESS_TIME);

        foreach (new Finder()->files()->in($root.'/packages/*/src')->name('*.php') as $file) {
            $path = 'packages/'.substr($file->getPathname(), \strlen($root.'/packages/'));
            $reads = $this->readsOfTheTime($file->getContents());

            if (isset(self::PROCESS_TIME[$path])) {
                $exempt[$path] = \count($reads);

                continue;
            }

            foreach ($reads as $line => $what) {
                $found[] = $path.':'.$line.' '.$what;
            }
        }

        self::assertSame([], $found);
        // An exempt file isn't exempt for a read added later: that one needs its own reason
        self::assertSame(array_map(static fn (array $why): int => $why[0], self::PROCESS_TIME), $exempt);
    }

    public function testTemplatesReadTheTimeOnlyFromTheClock(): void
    {
        $found = [];

        foreach (new Finder()->files()->in(\dirname(__DIR__, 2).'/packages/*/templates')->name('*.twig') as $file) {
            preg_match_all('/[\'"]now[\'"]\s*\|\s*date|\bdate\(\s*\)|\bdate\(\s*[\'"](?:now|today|tomorrow|yesterday|[+-]\s*\d)/', $file->getContents(), $matches, \PREG_OFFSET_CAPTURE);

            foreach ($matches[0] as [, $offset]) {
                $found[] = $file->getRelativePathname().':'.(substr_count($file->getContents(), "\n", 0, $offset) + 1);
            }
        }

        self::assertSame([], $found);
    }

    /**
     * The rule finds what it should, so an empty list above means something.
     */
    public function testTheRuleFindsEachWayOfReadingTheTime(): void
    {
        $code = <<<'PHP'
            <?php
            $a = new \DateTimeImmutable();
            $b = new \DateTime('now');
            $c = new \DateTimeImmutable('-2 minutes');
            $d = new \DateTimeImmutable('today', $zone);
            $e = new \DateTimeImmutable($value);
            $f = time();
            $g = date('Y');
            $h = strtotime('+1 day');
            $i = date_create_immutable();
            $j = $db->fetchOne('SELECT 1 WHERE expires_at > now()');
            $k = "UPDATE t SET at = CURRENT_TIMESTAMP";
            $l = mktime();
            $m = sprintf("c.published_at <= statement_timestamp() AND %s", $more);
            $n = $db->executeStatement('UPDATE t SET at = ?', ['now']);
            PHP;

        self::assertSame([2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15], array_keys($this->readsOfTheTime($code)));
    }

    public function testTheRuleLetsAbsoluteTimesThrough(): void
    {
        $code = <<<'PHP'
            <?php
            $a = $clock->now()->modify('-2 minutes');
            $b = new \DateTimeImmutable('@'.$seconds);
            $c = new \DateTimeImmutable('@1700000000');
            $d = new \DateTimeImmutable('2026-06-15 12:00', $zone);
            $e = \DateTimeImmutable::createFromFormat('U', (string) $seconds);
            $f = date('Y', $seconds);
            $g = Instant::parse($row['at']);
            $h = $db->fetchOne('SELECT 1 WHERE expires_at > :now', ['now' => $now]);
            $i = 'Nothing needs you now.';
            $j = hrtime(true);
            PHP;

        self::assertSame([], $this->readsOfTheTime($code));
    }

    /**
     * @return array<int, string> What reads the time, by line
     */
    private function readsOfTheTime(string $code): array
    {
        $nodes = new ParserFactory()->createForHostVersion()->parse($code) ?? [];
        $found = [];

        foreach (new NodeFinder()->find($nodes, static fn (Node $node): bool => true) as $node) {
            $what = match (true) {
                $node instanceof Expr\New_ && $node->class instanceof Node\Name && \in_array(ltrim($node->class->toString(), '\\'), ['DateTime', 'DateTimeImmutable'], true) => $this->isAbsolute($node->getArgs()[0] ?? null) ? null : 'new '.$node->class->toString().'()',
                $node instanceof Expr\FuncCall && $node->name instanceof Node\Name => match (strtolower(ltrim($node->name->toString(), '\\'))) {
                    'time', 'mktime', 'gmmktime', 'strtotime', 'date_create', 'date_create_immutable', 'localtime', 'getdate' => $node->name->toString().'()',
                    'date', 'gmdate', 'idate' => \count($node->args) < 2 ? $node->name->toString().'() without a time' : null,
                    default => null,
                },
                $node instanceof String_ || $node instanceof Node\InterpolatedStringPart => 1 === preg_match(self::SQL_FUNCTION, $node->value) || (1 === preg_match(self::SQL_KEYWORD, $node->value) && 1 === preg_match('/\b(?:SELECT|INSERT|UPDATE|DELETE|WHERE|SET|VALUES|AND|OR)\b/i', $node->value)) ? 'the database\'s time' : null,
                default => null,
            };

            if (null !== $what) {
                $found[$node->getStartLine()] = $what;
            }
        }

        // "now" (or "today"…) as a value for the database, which reads it as its own time
        $queries = new NodeFinder()->find($nodes, static fn (Node $node): bool => $node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && 1 === preg_match('/^(?:execute(?:Statement|Query)|fetch\w*|insert|update|delete|iterate\w*)$/', $node->name->toString()));

        foreach ($queries as $query) {
            \assert($query instanceof Expr\MethodCall);

            foreach (new NodeFinder()->findInstanceOf($query->getArgs(), Node\ArrayItem::class) as $item) {
                if ($item->value instanceof String_ && \in_array(strtolower(trim($item->value->value)), ['now', 'today', 'tomorrow', 'yesterday'], true)) {
                    $found[$item->getStartLine()] = 'the database\'s time, as a value';
                }
            }
        }

        ksort($found);

        return $found;
    }

    /**
     * A timestamp ("@…", also as the start of a concatenation) or a literal date: not "now", nothing, a
     * relative time, or a variable.
     */
    private function isAbsolute(?Node\Arg $argument): bool
    {
        if (!$argument instanceof Node\Arg) {
            return false;
        }

        $value = $argument->value;

        while ($value instanceof Expr\BinaryOp\Concat) {
            $value = $value->left;
        }

        return $value instanceof String_ && 1 === preg_match('/^(?:@|\d{4}-\d{2}-\d{2})/', $value->value);
    }
}
