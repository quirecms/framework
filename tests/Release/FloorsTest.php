<?php

declare(strict_types=1);

namespace App\Tests\Release;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * The check that no version Quire's packages allow has a known vulnerability (.github/floors.php), by
 * Composer itself: offline, from a package repository in files with its own advisories. gh is a script
 * that notes what it's asked.
 */
final class FloorsTest extends TestCase
{
    private const string SCRIPT = __DIR__.'/../../.github/floors.php';

    private string $tmp;

    #[\Override]
    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir().'/quire-floors-test-'.bin2hex(random_bytes(6));
        $this->file('bin/gh', <<<'SH'
            #!/bin/sh
            # GitHub finds no issue by the login gh itself gives the workflow's bot
            case "$*" in *'--author app/'*) echo '[]'; exit ;; esac
            [ "$1 $2" = "issue list" ] && { cat "$GH_FAKE/open.json"; exit; }
            printf '%s\n' "$*" >> "$GH_FAKE/asked.txt"
            SH);
        chmod($this->tmp.'/bin/gh', 0o755);
        $this->open([]);

        // Quire's core uses acme/lib, whose 1.0.0 is vulnerable; the optional quire/shop uses acme/pay.
        $this->packages(['acme/lib' => ['1.0.0', '1.2.0'], 'acme/pay' => ['2.0.0', '2.1.0'], 'acme/test-tool' => ['1.0.0']], ['acme/lib' => '1.0.0', 'acme/test-tool' => '1.0.0']);
        $this->quire('^1.0', '^2.0');
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->tmp);
    }

    public function testAVulnerableVersionThePackagesAllowIsFound(): void
    {
        $process = $this->check();

        self::assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame("Quire's packages allow versions with known vulnerabilities:\n- **acme/lib** 1.0.0: CVE-2026-12345 (high), Reads files not its own a x\n", $process->getOutput(), 'Its title as plain text; nothing of what only tests use.');
    }

    public function testNoneWhenThePackagesRefuseIt(): void
    {
        $this->quire('^1.2', '^2.0');
        $process = $this->check();

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('allow no version with a known vulnerability', $process->getOutput());
    }

    public function testAFlawThatStartsAfterTheLowestVersionIsFound(): void
    {
        $packages = ['acme/lib' => ['1.0.0', '1.1.0', '1.2.0'], 'acme/pay' => ['2.0.0'], 'acme/test-tool' => ['1.0.0']];
        $this->packages($packages, ['acme/lib' => '>=1.1.0,<1.2.0']);
        $process = $this->check();
        self::assertSame(1, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('**acme/lib** 1.1.0: CVE-2026-12345', $process->getOutput());

        // Refused, the versions on both sides stay allowed
        $this->quire('^1.0', '^2.0', ['acme/lib' => '>=1.1.0 <1.2.0']);
        $process = $this->check();
        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
    }

    public function testAPackageTheApplicationRequiresItselfIsCheckedToo(): void
    {
        // As before 0.7; and an advisory of versions far from the ones it allows
        $this->packages(['acme/lib' => ['0.9.0', '1.2.0', '1.3.0'], 'acme/pay' => ['2.0.0'], 'acme/test-tool' => ['1.0.0']], ['acme/lib' => '<1.0.0|=1.2.0']);

        foreach (['^1.2' => 1, '^1.3' => 0] as $constraint => $status) {
            $this->quire('^1.0', '^2.0', application: ['acme/lib' => $constraint]);
            $process = $this->check();
            self::assertSame($status, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        }
    }

    public function testNoneIsNeverSaidWithoutTheAdvisories(): void
    {
        foreach (['missing.json' => null, 'broken.json' => 'Bad gateway', 'error.json' => '{"status": "error"}'] as $name => $answer) {
            if (null !== $answer) {
                $this->file($name, $answer);
            }

            $process = $this->check(['--issue=0.7.0'], $name);
            self::assertSame(2, $process->getExitCode(), $name);
            self::assertSame('', $process->getOutput(), $name);
        }

        self::assertSame(2, $this->check(['--advisories=file://'.$this->tmp.'/advisories.json'])->getExitCode(), 'Given twice: not the default instead.');
        self::assertSame('', $this->asked(), 'An open issue stays open.');
    }

    public function testAnOptionalExtensionsAreFoundToo(): void
    {
        $this->packages(['acme/lib' => ['1.2.0'], 'acme/pay' => ['2.0.0', '2.1.0'], 'acme/test-tool' => ['1.0.0']], ['acme/pay' => '2.0.0']);

        self::assertStringContainsString('**acme/pay** 2.0.0', $this->check()->getOutput());
    }

    public function testItSaysWhenItCantTell(): void
    {
        $this->quire('^9.0', '^2.0');
        $process = $this->check(['--issue=0.7.0']);

        self::assertSame(2, $process->getExitCode());
        self::assertStringContainsString('Composer can\'t resolve the ', $process->getErrorOutput());
        self::assertFileDoesNotExist($this->tmp.'/asked.txt', 'An open issue stays open.');
    }

    public function testOneIssueIsKeptWhileThereAreSome(): void
    {
        $this->keepIssue('0.7.0');
        self::assertStringStartsWith('issue create --title Quire allows versions with known vulnerabilities --body Quire 0.7.0 allows versions', $asked = $this->asked());

        // The next day, nothing new: GitHub gives the text with its own line endings
        $body = explode('--body ', trim($asked), 2)[1];
        $this->open([['number' => 7, 'title' => 'Another', 'body' => ''], ['number' => 8, 'title' => 'Quire allows versions with known vulnerabilities', 'body' => str_replace("\n", "\r\n", $body)]]);
        $this->keepIssue('0.7.0');
        self::assertSame('', $this->asked());

        // Another list: its text changes, and a comment tells who follows it
        $this->keepIssue('0.7.1');
        $asked = $this->asked();
        self::assertStringStartsWith('issue edit 8 --body Quire 0.7.1 allows versions', $asked);
        self::assertStringEndsWith("issue comment 8 --body The list above changed.\n", $asked);

        // None left
        $this->quire('^1.2', '^2.0');
        $this->keepIssue('0.7.2');
        self::assertStringStartsWith('issue close 8 --comment Quire 0.7.2 allows no version', $this->asked());

        $this->open([]);
        $this->keepIssue('0.7.2');
        self::assertSame('', $this->asked());
    }

    public function testAnotherPersonsIssueOfThatTitleIsLeftAlone(): void
    {
        $this->open([['number' => 9, 'title' => 'Quire allows versions with known vulnerabilities', 'body' => 'Mine', 'author' => ['is_bot' => false, 'login' => 'somebody']]]);
        $this->keepIssue('0.7.0');
        self::assertStringStartsWith('issue create --title Quire allows versions', $this->asked());

        $this->quire('^1.2', '^2.0');
        $this->keepIssue('0.7.1');
        self::assertSame('', $this->asked(), 'It stays open.');
    }

    /**
     * @param list<string> $arguments
     */
    private function check(array $arguments = [], string $advisories = 'advisories.json'): Process
    {
        $process = new Process(['php', self::SCRIPT, '--root='.$this->tmp.'/quire', '--advisories=file://'.$this->tmp.'/'.$advisories, ...$arguments], null, ['PATH' => $this->tmp.'/bin:'.getenv('PATH'), 'GH_FAKE' => $this->tmp, 'COMPOSER_HOME' => $this->tmp.'/composer']);
        $process->run();

        return $process;
    }

    private function keepIssue(string $version): void
    {
        $process = $this->check(['--issue='.$version]);
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    private function asked(): string
    {
        $asked = is_file($this->tmp.'/asked.txt') ? (string) file_get_contents($this->tmp.'/asked.txt') : '';
        new Filesystem()->remove($this->tmp.'/asked.txt');

        return $asked;
    }

    /**
     * @param list<array{number: int, title: string, body: string, author?: array{is_bot: bool, login: string}}> $issues By the workflow, unless they name their author
     */
    private function open(array $issues): void
    {
        $this->json('open.json', array_map(static fn (array $issue): array => $issue + ['author' => ['is_bot' => true, 'login' => 'app/github-actions']], $issues));
    }

    /**
     * @param array<string, string> $conflict
     * @param array<string, string> $application What it requires beside Quire's packages
     */
    private function quire(string $lib, string $pay, array $conflict = [], array $application = []): void
    {
        $this->json('quire/composer.json', [
            'require' => ['quire/core' => '^0.7', ...$application],
            'require-dev' => ['quire/fixture-one' => '1.0.0', 'quire/shop' => '^0.7', 'quire/testing' => '^0.7', 'acme/test-tool' => '^1.0'],
            'repositories' => [
                ['type' => 'path', 'url' => 'packages/*', 'options' => ['versions' => ['quire/core' => '0.7.x-dev', 'quire/shop' => '0.7.x-dev']]],
                ['type' => 'composer', 'url' => 'file://'.$this->tmp.'/packagist'],
                ['packagist.org' => false],
            ],
        ]);
        $this->json('quire/packages/core/composer.json', ['name' => 'quire/core', 'require' => ['acme/lib' => $lib], ...([] === $conflict ? [] : ['conflict' => $conflict])]);

        $this->json('quire/packages/shop/composer.json', ['name' => 'quire/shop', 'require' => ['acme/pay' => $pay]]);
    }

    /**
     * @param array<string, list<string>> $packages
     * @param array<string, string>       $vulnerable
     */
    private function packages(array $packages, array $vulnerable): void
    {
        $url = 'file://'.$this->tmp.'/packagist';
        $this->json('packagist/packages.json', ['packages' => [], 'metadata-url' => $url.'/p2/%package%.json', 'available-packages' => array_keys($packages), 'security-advisories' => ['metadata' => true, 'query-all' => true]]);

        $advisories = array_map(static fn (string $package, string $versions): array => [['advisoryId' => 'PKSA-test-'.basename($package), 'packageName' => $package, 'affectedVersions' => $versions, 'title' => "Reads files not its own\n<a>@x", 'cve' => 'CVE-2026-12345', 'link' => null, 'reportedAt' => '2026-12-01T00:00:00+00:00', 'sources' => [], 'severity' => 'high']], array_keys($vulnerable), $vulnerable);
        $advisories = array_combine(array_keys($vulnerable), $advisories);
        $this->json('advisories.json', ['advisories' => $advisories]);

        foreach ($packages as $name => $versions) {
            $this->json('packagist/p2/'.$name.'.json', [
                'packages' => [$name => array_map(static fn (string $version): array => ['name' => $name, 'version' => $version, 'dist' => ['type' => 'zip', 'url' => 'https://example.com/a.zip', 'reference' => $version]], $versions)],
                'security-advisories' => $advisories[$name] ?? [],
            ]);
            $this->json('packagist/p2/'.$name.'~dev.json', ['packages' => [$name => []]]);
        }
    }

    /**
     * @param array<mixed> $value
     */
    private function json(string $path, array $value): void
    {
        $this->file($path, json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
    }

    private function file(string $path, string $content): void
    {
        new Filesystem()->dumpFile($this->tmp.'/'.$path, $content);
    }
}
