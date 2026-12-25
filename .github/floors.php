<?php

/*
 * Checks that the lowest versions Quire's packages allow have no known vulnerabilities (Packagist's
 * advisories). composer.lock says what Quire is tested with; a site can keep any version the packages
 * allow, so one with a vulnerability has to be refused by them: raise the requirement or the "conflict"
 * of packages/core/composer.json, and release it. Then updating Quire brings the fix.
 *
 *   php .github/floors.php [--root=<dir>] [--issue=<version>]
 *
 * --root   the framework's checkout (this one by default), e.g. a release's
 * --issue  keeps one open GitHub issue about that release instead of failing: opened with the first
 *          vulnerability, changed when the list does, closed once there's none. Needs gh, with GH_TOKEN
 *          and GH_REPO.
 *
 * Exits with 0 (none, or the issue says so), 1 (some) or 2 (it can't tell). Plain PHP 8.4 or newer and
 * Composer, which only resolves versions: nothing is installed, no package's code runs.
 */

declare(strict_types=1);

const TITLE = 'Quire allows versions with known vulnerabilities';

function fail(string $message): never
{
    fwrite(\STDERR, 'floors: '.$message."\n");
    exit(2);
}

/**
 * @param list<string> $command
 *
 * @return array{int, string, string} Its exit status, output and errors
 */
function run(array $command, ?string $directory = null): array
{
    // The errors in a file: read after the output, a full pipe would stop the command
    $errors = tmpfile() ?: fail('Can\'t make a temporary file.');
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => $errors], $pipes, $directory);

    if (!is_resource($process)) {
        fail('Can\'t run '.$command[0].'.');
    }

    $output = (string) stream_get_contents($pipes[1]);
    $status = proc_close($process);
    rewind($errors);

    return [$status, $output, trim((string) stream_get_contents($errors))];
}

/**
 * @return array<mixed>
 */
function read(string $json, string $what): array
{
    try {
        $value = json_decode($json, true, 64, \JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        fail($what.' isn\'t JSON.');
    }

    return is_array($value) ? $value : fail($what.' isn\'t a JSON object or list.');
}

/**
 * What a site could require: the application's packages, and those of Quire only its development has
 * (the optional extensions), but not what's for tests.
 *
 * @return array<string, mixed> A composer.json
 */
function project(string $root): array
{
    $application = read((string) @file_get_contents($root.'/composer.json'), $root.'/composer.json');
    $require = is_array($application['require'] ?? null) ? $application['require'] : [];

    foreach (is_array($application['require-dev'] ?? null) ? $application['require-dev'] : [] as $package => $constraint) {
        if (str_starts_with((string) $package, 'quire/') && !str_starts_with((string) $package, 'quire/fixture-') && 'quire/testing' !== $package) {
            $require[$package] = $constraint;
        }
    }

    $repositories = [];

    foreach (is_array($application['repositories'] ?? null) ? $application['repositories'] : [] as $key => $repository) {
        if (is_array($repository) && 'path' === ($repository['type'] ?? null) && is_string($repository['url'] ?? null)) {
            $repository['url'] = $root.'/'.$repository['url'];
        }

        $repositories[$key] = $repository;
    }

    return [
        'require' => $require,
        'repositories' => $repositories,
        'minimum-stability' => 'dev',
        'prefer-stable' => true,
        // The vulnerable versions are what's looked for: Composer mustn't step over them.
        'config' => ['audit' => ['block-insecure' => false]],
    ];
}

/**
 * @return list<string> The vulnerabilities, a line of Markdown each
 */
function vulnerabilities(string $root): array
{
    $directory = sys_get_temp_dir().'/quire-floors-'.bin2hex(random_bytes(6));

    if (!mkdir($directory, 0o700)) {
        fail('Can\'t make '.$directory.'.');
    }

    try {
        file_put_contents($directory.'/composer.json', json_encode(project($root), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
        [$status, , $errors] = run(['composer', 'update', '--prefer-lowest', '--no-install', '--no-scripts', '--no-plugins', '--no-audit', '--no-interaction', '--no-progress', '--ignore-platform-req=ext-*'], $directory);

        if (0 !== $status) {
            fail("Composer can't resolve the lowest versions:\n".$errors);
        }

        [, $output, $errors] = run(['composer', 'audit', '--locked', '--no-plugins', '--format=json', '--abandoned=ignore', '--no-interaction'], $directory);
        $advisories = read($output, 'Composer\'s audit ('.$errors.')')['advisories'] ?? fail('Composer\'s audit has no advisories.');
        $locked = [];

        foreach ((array) (read((string) file_get_contents($directory.'/composer.lock'), 'composer.lock')['packages'] ?? []) as $package) {
            if (is_array($package) && is_string($package['name'] ?? null) && is_string($package['version'] ?? null)) {
                $locked[$package['name']] = ltrim($package['version'], 'v');
            }
        }
    } finally {
        array_map(unlink(...), glob($directory.'/*') ?: []);
        rmdir($directory);
    }

    $lines = [];

    foreach ((array) $advisories as $package => $list) {
        foreach ((array) $list as $advisory) {
            $text = static fn (string $key): string => is_array($advisory) && is_string($advisory[$key] ?? null) ? $advisory[$key] : '';
            $id = '' !== $text('cve') ? $text('cve') : $text('advisoryId');
            // Others write the titles: one line, and none of Markdown's or GitHub's own characters
            $title = trim((string) preg_replace('/[^\p{L}\p{N} .,:;\/()\'-]+/u', ' ', $text('title')));
            $lines[] = sprintf('- **%s** %s: %s%s, %s', $package, $locked[$package] ?? '?', $id, '' !== $text('severity') ? ' ('.$text('severity').')' : '', $title);
        }
    }

    sort($lines);

    return $lines;
}

/**
 * @param list<string> $arguments
 */
function gh(array $arguments): string
{
    [$status, $output, $errors] = run(['gh', ...$arguments]);

    return 0 === $status ? $output : fail('gh '.$arguments[0].' '.$arguments[1].' failed: '.$errors);
}

/**
 * @param list<string> $lines
 */
function issue(string $version, array $lines): void
{
    $body = sprintf("The lowest versions Quire %s allows have known vulnerabilities:\n\n%s\n\nA site gets the fixed versions with its updates, unless something holds them back. To fix it in Quire, refuse these versions in `packages/core/composer.json` and release it. This issue follows the newest release, and closes once there are none.", $version, implode("\n", $lines));
    $open = null;

    foreach (read(gh(['issue', 'list', '--state', 'open', '--author', 'app/github-actions', '--limit', '100', '--json', 'number,title,body']), 'gh\'s list of issues') as $issue) {
        if (is_array($issue) && TITLE === ($issue['title'] ?? null) && is_int($issue['number'] ?? null)) {
            $open = ['number' => (string) $issue['number'], 'body' => is_string($issue['body'] ?? null) ? $issue['body'] : ''];
        }
    }

    match (true) {
        [] === $lines && null === $open => null,
        [] === $lines => gh(['issue', 'close', $open['number'], '--comment', sprintf('The lowest versions Quire %s allows have no known vulnerabilities.', $version)]),
        null === $open => gh(['issue', 'create', '--title', TITLE, '--body', $body]),
        // GitHub may give the text back with its own line endings
        $body === trim(str_replace("\r\n", "\n", $open['body'])) => null,
        // An edit notifies nobody: the comment does
        default => gh(['issue', 'edit', $open['number'], '--body', $body]).gh(['issue', 'comment', $open['number'], '--body', 'The list above changed.']),
    };
}

$options = getopt('', ['root:', 'issue:']);
$root = realpath(is_string($options['root'] ?? null) ? $options['root'] : dirname(__DIR__)) ?: fail('There\'s no such folder.');
$lines = vulnerabilities($root);

echo [] === $lines ? "The lowest versions Quire's packages allow have no known vulnerabilities.\n" : "Quire's packages allow versions with known vulnerabilities:\n".implode("\n", $lines)."\n";

if (is_string($options['issue'] ?? null)) {
    issue($options['issue'], $lines);
} elseif ([] !== $lines) {
    exit(1);
}
