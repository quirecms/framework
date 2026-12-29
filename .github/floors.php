<?php

/*
 * Checks that Quire's packages allow no version with a known vulnerability (Packagist's advisories).
 * composer.lock says what Quire is tested with; a site can keep any version the packages allow, so one
 * with a vulnerability has to be refused by them: raise the requirement or the "conflict" of
 * packages/core/composer.json, and release it. Then updating Quire brings the fix.
 *
 *   php .github/floors.php [--root=<dir>] [--issue=<version>] [--advisories=<url>]
 *
 * --root        the framework's checkout (this one by default), e.g. a release's
 * --issue       keeps one open GitHub issue about that release instead of failing: opened with the first
 *               vulnerability, changed when the list does, closed once there's none. Needs gh, with
 *               GH_TOKEN and GH_REPO.
 * --advisories  where the advisories are (Packagist's API by default; tests give a file, file://…)
 *
 * It resolves the lowest and the newest versions the packages allow, for which packages there are, then
 * asks Composer for a vulnerable version of each that has advisories: a flaw can start in a later
 * version than the lowest. What Composer can resolve, a site can have.
 *
 * Not checked: a package that only versions between the lowest and the newest bring in.
 *
 * Exits with 0 (none, or the issue says so), 1 (some) or 2 (it can't tell). Plain PHP 8.4 or newer and
 * Composer, which only resolves versions: nothing is installed, no package's code runs.
 */

declare(strict_types=1);

const TITLE = 'Quire allows versions with known vulnerabilities';
const UPDATE = ['composer', 'update', '--no-install', '--no-scripts', '--no-plugins', '--no-audit', '--no-interaction', '--no-progress', '--ignore-platform-req=ext-*'];
// Composer runs at once
const PARALLEL = 4;

function fail(string $message): never
{
    fwrite(\STDERR, 'floors: '.$message."\n");
    exit(2);
}

/**
 * Runs commands, a few at once.
 *
 * @param array<string, array{list<string>, ?string}> $commands Each one's command and folder
 *
 * @return array<string, array{int, string, string}> Each one's exit status, output and errors
 */
function runs(array $commands): array
{
    $results = [];
    $running = [];

    while ([] !== $commands || [] !== $running) {
        while ([] !== $commands && count($running) < PARALLEL) {
            $key = array_key_first($commands);
            [$command, $directory] = $commands[$key];
            unset($commands[$key]);
            // In files: a full pipe would stop the command
            $output = tmpfile() ?: fail('Can\'t make a temporary file.');
            $errors = tmpfile() ?: fail('Can\'t make a temporary file.');
            $process = proc_open($command, [1 => $output, 2 => $errors], $pipes, $directory);

            if (!is_resource($process)) {
                fail('Can\'t run '.$command[0].'.');
            }

            $running[$key] = [$process, $output, $errors];
        }

        foreach ($running as $key => [$process, $output, $errors]) {
            $status = proc_get_status($process);

            if (!$status['running']) {
                proc_close($process);
                rewind($output);
                rewind($errors);
                $results[$key] = [$status['exitcode'], (string) stream_get_contents($output), trim((string) stream_get_contents($errors))];
                unset($running[$key]);
            }
        }

        usleep(20_000);
    }

    return $results;
}

/**
 * @param list<string> $command
 *
 * @return array{int, string, string} Its exit status, output and errors
 */
function run(array $command, ?string $directory = null): array
{
    return runs(['' => [$command, $directory]])[''];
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
 * @return array{require: array<mixed>, repositories: array<mixed>, minimum-stability: string, prefer-stable: bool, config: array<mixed>} A composer.json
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
 * @return array<string, string> The packages of a composer.lock, with their versions
 */
function locked(string $file): array
{
    $lock = read((string) @file_get_contents($file), $file);
    $versions = [];

    foreach ((array) ($lock['packages'] ?? []) as $package) {
        if (is_array($package) && is_string($package['name'] ?? null) && is_string($package['version'] ?? null)) {
            $versions[$package['name']] = ltrim($package['version'], 'v');
        }
    }

    return $versions;
}

/**
 * @param list<string> $packages
 *
 * @return array<string, string> The packages with advisories, each with the versions all of them affect
 */
function affected(array $packages, string $url): array
{
    // A test's file takes no query
    $query = str_starts_with($url, 'file://') ? '' : '?'.http_build_query(['packages' => $packages]);
    $context = stream_context_create(['http' => ['timeout' => 60, 'user_agent' => 'quirecms-framework']]);
    $answer = @file_get_contents($url.$query, false, $context);
    $advisories = read(false === $answer ? fail('Can\'t get the advisories from '.$url.'.') : $answer, 'The advisories')['advisories'] ?? null;

    if (!is_array($advisories)) {
        fail('The answer of '.$url.' has no advisories.');
    }

    $affected = [];

    foreach (array_intersect_key($advisories, array_flip($packages)) as $package => $list) {
        $versions = [];

        foreach ((array) $list as $advisory) {
            $versions[] = is_array($advisory) && is_string($advisory['affectedVersions'] ?? null) && '' !== $advisory['affectedVersions'] ? $advisory['affectedVersions'] : fail('An advisory of '.$package.' doesn\'t say which versions it affects.');
        }

        if ([] !== $versions) {
            $affected[(string) $package] = implode('|', $versions);
        }
    }

    ksort($affected);

    return $affected;
}

/**
 * @return list<string> The vulnerabilities, a line of Markdown each
 */
function vulnerabilities(string $root, string $advisories): array
{
    $directory = sys_get_temp_dir().'/quire-floors-'.bin2hex(random_bytes(6));
    $project = project($root);
    // With what's required beside the application's own: by a package made up here, since Composer takes
    // no second constraint for a package the application requires itself
    $folder = static function (string $name, array $require = []) use ($directory, $project): string {
        if (!mkdir($directory.'/'.$name, 0o700, true)) {
            fail('Can\'t make '.$directory.'/'.$name.'.');
        }

        if ([] !== $require) {
            $project['repositories'][] = ['type' => 'package', 'package' => ['name' => 'quire/floors-check', 'version' => '1.0.0', 'type' => 'metapackage', 'require' => $require]];
            $project['require']['quire/floors-check'] = '1.0.0';
        }

        file_put_contents($directory.'/'.$name.'/composer.json', json_encode($project, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));

        return $directory.'/'.$name;
    };

    // Not "finally": exit() skips it
    register_shutdown_function(static function () use ($directory): void {
        array_map(unlink(...), glob($directory.'/*/*') ?: []);
        array_map(rmdir(...), glob($directory.'/*') ?: []);
        @rmdir($directory);
    });

    // Which packages a site has beside Quire's: some come only with older or newer versions of others.
    // (Not composer.lock's: it has the development's too.)
    $ends = ['lowest' => [[...UPDATE, '--prefer-lowest'], $folder('lowest')], 'newest' => [UPDATE, $folder('newest')]];
    $packages = [];

    foreach (runs($ends) as $end => [$status, , $errors]) {
        if (0 !== $status) {
            fail("Composer can't resolve the ".$end." versions:\n".$errors);
        }

        $packages += locked($ends[$end][1].'/composer.lock');
    }

    $updates = [];

    foreach (affected(array_keys($packages), $advisories) as $package => $versions) {
        $updates[$package] = [UPDATE, $folder(str_replace('/', '~', $package), [$package => $versions])];
    }

    $audits = [];
    $found = [];

    foreach (runs($updates) as $package => [$status, , $errors]) {
        if (0 !== $status) {
            // Composer wraps its messages
            if (!str_contains((string) preg_replace('/\s+/', ' ', $errors), 'could not be resolved to an installable set')) {
                fail('Composer failed for '.$package.":\n".$errors);
            }

            continue;
        }

        $folderOf = $updates[$package][1];
        $found[$package] = locked($folderOf.'/composer.lock')[$package] ?? fail('Composer resolved '.$package.' without it.');
        $audits[$package] = [['composer', 'audit', '--locked', '--no-plugins', '--format=json', '--abandoned=ignore', '--no-interaction'], $folderOf];
    }

    $lines = [];

    foreach (runs($audits) as $package => [, $output, $errors]) {
        $list = (array) (read($output, 'Composer\'s audit ('.$errors.')')['advisories'] ?? fail('Composer\'s audit has no advisories.'));

        foreach ((array) ($list[$package] ?? fail('Composer\'s audit doesn\'t know the advisories of '.$package.' '.$found[$package].'.')) as $advisory) {
            $text = static fn (string $key): string => is_array($advisory) && is_string($advisory[$key] ?? null) ? $advisory[$key] : '';
            $id = '' !== $text('cve') ? $text('cve') : $text('advisoryId');
            // Others write the titles: one line, and none of Markdown's or GitHub's own characters
            $title = trim((string) preg_replace('/[^\p{L}\p{N} .,:;\/()\'-]+/u', ' ', $text('title')));
            $lines[] = sprintf('- **%s** %s: %s%s, %s', $package, $found[$package], $id, '' !== $text('severity') ? ' ('.$text('severity').')' : '', $title);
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
    $body = sprintf("Quire %s allows versions with known vulnerabilities, for each package the newest such version:\n\n%s\n\nA site gets the fixed versions with its updates, unless something holds them back. To fix it in Quire, refuse these versions in `packages/core/composer.json` and release it. This issue follows the newest release, and closes once there are none.", $version, implode("\n", $lines));
    $open = null;

    // Every open issue, and the author compared here: GitHub's own filter finds none by the login gh gives
    foreach (read(gh(['issue', 'list', '--state', 'open', '--limit', '1000', '--json', 'number,title,body,author']), 'gh\'s list of issues') as $issue) {
        if (is_array($issue) && TITLE === ($issue['title'] ?? null) && is_int($issue['number'] ?? null) && 'app/github-actions' === ($issue['author']['login'] ?? null)) {
            $open = ['number' => (string) $issue['number'], 'body' => is_string($issue['body'] ?? null) ? $issue['body'] : ''];
        }
    }

    match (true) {
        [] === $lines && null === $open => null,
        [] === $lines => gh(['issue', 'close', $open['number'], '--comment', sprintf('Quire %s allows no version with a known vulnerability.', $version)]),
        null === $open => gh(['issue', 'create', '--title', TITLE, '--body', $body]),
        // GitHub may give the text back with its own line endings
        $body === trim(str_replace("\r\n", "\n", $open['body'])) => null,
        // An edit notifies nobody: the comment does
        default => gh(['issue', 'edit', $open['number'], '--body', $body]).gh(['issue', 'comment', $open['number'], '--body', 'The list above changed.']),
    };
}

$options = getopt('', ['root:', 'issue:', 'advisories:']);

foreach ($options as $name => $value) {
    if (!is_string($value)) {
        fail('--'.$name.' is given once.');
    }
}

$root = realpath(is_string($options['root'] ?? null) ? $options['root'] : dirname(__DIR__)) ?: fail('There\'s no such folder.');
$lines = vulnerabilities($root, is_string($options['advisories'] ?? null) ? $options['advisories'] : 'https://packagist.org/api/security-advisories/');

echo [] === $lines ? "Quire's packages allow no version with a known vulnerability.\n" : "Quire's packages allow versions with known vulnerabilities:\n".implode("\n", $lines)."\n";

if (is_string($options['issue'] ?? null)) {
    issue($options['issue'], $lines);
} elseif ([] !== $lines) {
    exit(1);
}
