<?php

declare(strict_types=1);

namespace Quire\Tests\Theme;

use PHPUnit\Framework\TestCase;
use Quire\Theme\Internal\UnguardedUrlCheck;
use Quire\Theme\ThemeProblem;

/**
 * quire_url() is null for an item without a page of its own: a link that prints it as it is leads back to
 * the page it's on.
 */
final class UnguardedUrlCheckTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/quire-unguarded-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $files = glob($this->dir.'/*');
        array_map(unlink(...), false === $files ? [] : $files);
        rmdir($this->dir);
    }

    public function testWarnsAboutALinkThatPrintsTheUrlAsItIs(): void
    {
        $problems = $this->check(<<<'TWIG'
            <h3><a href="{{ quire_url(item) }}">{{ item.title }}</a></h3>
            <a href='{{- quire_url(post, true) -}}'>Share</a>
            <img src="{{ quire_url(quire_content('page').first()) }}">
            TWIG);

        self::assertSame([1, 2, 3], array_map(static fn (ThemeProblem $problem): int => (int) preg_replace('/^card\.html\.twig line (\d+):.*$/s', '$1', $problem->message), $problems));
        self::assertStringContainsString('Since Quire 0.7 it\'s null for an item without a page of its own', $problems[0]->message);
    }

    public function testALinkThatHandlesNullIsFine(): void
    {
        self::assertSame([], $this->check(<<<'TWIG'
            {% set url = quire_url(item) %}{% if url %}<a href="{{ url }}">{{ item.title }}</a>{% endif %}
            <a href="{{ quire_url(item) ?: item.fields.site_url }}">Elsewhere</a>
            <a href="{{ quire_url(item) ?? '#' }}">Or here</a>
            <a href="{{ quire_url(item)|default('/') }}">Home</a>
            {% if quire_url(item) is not null %}<a href="{{ quire_url(item) }}">Guarded first</a>{% endif %}
            {% if quire_url(item) %}<a href="{{ quire_url(item) }}">Guarded so</a>{% endif %}
            <a href="{{ quire_listing_url('post') }}">All posts</a>
            TWIG));
    }

    public function testTheDefaultThemesOwnTemplatesHandleNull(): void
    {
        $root = \dirname(__DIR__, 3).'/theme-default/templates';
        $templates = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), '.twig')) {
                $templates[substr($file->getPathname(), \strlen($root) + 1)] = $file->getPathname();
            }
        }

        self::assertNotEmpty($templates);
        self::assertSame([], array_map(static fn (ThemeProblem $problem): string => $problem->message, new UnguardedUrlCheck()->check('quire-theme-default', $templates)));
    }

    /**
     * @return list<ThemeProblem>
     */
    private function check(string $template): array
    {
        file_put_contents($this->dir.'/card.html.twig', $template);

        return new UnguardedUrlCheck()->check('acme', ['card.html.twig' => $this->dir.'/card.html.twig']);
    }
}
