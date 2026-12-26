<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;

/**
 * Another database session, in a process of its own: it runs its statements and keeps their locks until
 * someone waits for it, then runs what's left and commits. So a test meets the exact moment in which two
 * people do something at once, without guessing how long anything takes.
 */
final readonly class OtherSession
{
    private const string SCRIPT = <<<'PHP'
        [$dsn, $user, $password, $first, $then] = json_decode(stream_get_contents(STDIN), true);
        $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->beginTransaction();
        foreach ($first as [$sql, $parameters]) { $pdo->prepare($sql)->execute($parameters); }
        echo "ready\n";
        $met = false;
        for ($i = 0; $i < 1000 && !$met; ++$i) {
            usleep(10000);
            $met = (bool) $pdo->query('SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE pg_backend_pid() = ANY(pg_blocking_pids(pid)))')->fetchColumn();
        }
        foreach ($then as [$sql, $parameters]) { $pdo->prepare($sql)->execute($parameters); }
        $pdo->commit();
        echo $met ? "met\n" : "alone\n";
        PHP;

    /**
     * @param resource             $process
     * @param array<int, resource> $pipes
     */
    private function __construct(
        private mixed $process,
        private array $pipes,
    ) {
    }

    /**
     * Returns once the first statements ran and hold their locks.
     *
     * @param list<array{string, list<mixed>}> $first
     * @param list<array{string, list<mixed>}> $then  Once someone waits for it
     */
    public static function start(Connection $connection, array $first, array $then = []): self
    {
        /** @var array{host: string, port: int, user: string, password: string, dbname: string} $params */
        $params = $connection->getParams();
        $process = proc_open([\PHP_BINARY, '-r', self::SCRIPT], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        \assert(\is_resource($process));
        $dsn = \sprintf('pgsql:host=%s;port=%d;dbname=%s', $params['host'], $params['port'], $params['dbname']);
        fwrite($pipes[0], json_encode([$dsn, $params['user'], $params['password'], $first, $then], \JSON_THROW_ON_ERROR));
        fclose($pipes[0]);

        if ("ready\n" !== fgets($pipes[1])) {
            throw new \RuntimeException('The other session failed: '.stream_get_contents($pipes[2]));
        }

        return new self($process, $pipes);
    }

    /**
     * Whether someone waited for it. Call it when the other side is done.
     */
    public function met(): bool
    {
        $met = "met\n" === fgets($this->pipes[1]);
        $error = (string) stream_get_contents($this->pipes[2]);
        proc_close($this->process);

        return '' === $error ? $met : throw new \RuntimeException('The other session failed: '.$error);
    }
}
