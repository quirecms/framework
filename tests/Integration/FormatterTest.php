<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;
use Quire\Fixtures\Hello\Formatter\GreetingShortcode;
use Quire\Formatter\CompiledText;
use Quire\Formatter\Exception\UnknownFormatException;
use Quire\Formatter\FormatContext;
use Quire\Formatter\Formatter;
use Quire\Formatter\Internal\ShortcodeBlocks;
use Quire\Formatter\Internal\StructureMark;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The formatter with core's formats and profiles, and the fixture extension's shortcodes and processors.
 */
final class FormatterTest extends KernelTestCase
{
    private Formatter $formatter;

    protected function setUp(): void
    {
        $this->formatter = self::getContainer()->get(Formatter::class);
    }

    public function testMarkdown(): void
    {
        $html = $this->markdown("## Getting started\n\n- [x] Done\n- ~~old~~\n\n| a |\n|---|\n| 1 |\n\n```php\necho 1;\n```\n\nVisit https://quirecms.com");

        self::assertStringContainsString('<h2 id="h-getting-started">Getting started</h2>', $html, 'Heading ids are prefixed, so they never meet a theme\'s own.');
        self::assertStringContainsString('<li data-task="done" data-state="Done"><input checked="" disabled="" type="checkbox" aria-label="Done"><span class="quire-task-text"> Done</span>', $html);
        self::assertStringContainsString('<del>old</del>', $html);
        self::assertStringContainsString('<td role="cell" data-label="a" data-kind="num">1</td>', $html);
        self::assertStringContainsString('<code class="language-php">echo 1;', $html);
        self::assertStringContainsString('<a href="https://quirecms.com">https://quirecms.com</a>', $html);
    }

    public function testUnsafeMarkupNeverSurvives(): void
    {
        $html = $this->markdown("<script>alert(1)</script>\n\n[a](javascript:alert(1)) <img src=x onerror=alert(1)>\n\n<b onclick=\"x()\">bold</b>");

        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringNotContainsString('<img', $html, 'Raw HTML in Markdown is escaped by default.');
        self::assertStringContainsString('&lt;script&gt;', $html);

        $html = $this->formatter->render('<p onclick="x()">Hi <script>alert(1)</script><iframe src="https://evil.example"></iframe><a href="javascript:x()">a</a></p>', 'html');

        self::assertSame('<p>Hi <a>a</a></p>', $html);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function attacks(): iterable
    {
        yield 'script' => ['<script>alert(1)</script>'];
        yield 'event handler' => ['<img src="x" onerror="alert(1)">'];
        yield 'javascript link' => ['<a href="javascript:alert(1)">x</a>'];
        yield 'entity-encoded javascript' => ['<a href="&#106;avascript:alert(1)">x</a>'];
        yield 'markdown javascript link' => ['[x](javascript:alert(1)) [y](<javascript:alert(1)>) [z](JaVaScRiPt:alert(1))'];
        yield 'data uri' => ['<a href="data:text/html;base64,PHNjcmlwdD4=">x</a> ![i](data:image/svg+xml;base64,PHN2Zz4=)'];
        yield 'svg' => ['<svg onload="alert(1)"><script>alert(1)</script></svg>'];
        yield 'style' => ['<p style="background:url(javascript:alert(1))">x</p><style>*{}</style>'];
        yield 'iframe' => ['<iframe src="https://evil.example"></iframe>'];
        yield 'form' => ['<form action="https://evil.example"><input name="password"><button>Go</button></form>'];
        yield 'shortcode attribute' => ['[[greeting name="<script>alert(1)</script>"]] [[greeting name=\'<img src=x onerror=alert(1)>\']]'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('attacks')]
    public function testAttacksAreNeutralised(string $source): void
    {
        foreach (['content' => ['markdown', 'text', 'html'], 'comment' => ['markdown', 'text'], 'review' => ['markdown']] as $profile => $formats) {
            foreach ($formats as $format) {
                $this->assertSafe($this->formatter->render($source, $format, $profile), \sprintf('The "%s" profile, format %s', $profile, $format));
            }
        }
    }

    public function testLongTextIsNotCut(): void
    {
        $long = str_repeat('word ', 10_000);

        // The sanitiser's default limit (20 000 characters) would silently cut it.
        self::assertStringEndsWith("word</p>\n", $this->formatter->render($long, 'text'));
        self::assertGreaterThan(49_000, \strlen($this->markdown($long)));
    }

    public function testShortcodes(): void
    {
        $html = $this->markdown("Say [[greeting name=\"Ada Lovelace\"]] and `[[greeting]]`.\n\n[[greeting name=Grace]]\n\n[[unknown x=1]]\n\n    [[greeting]]");

        self::assertStringContainsString('<p>Say <strong>Hello, Ada Lovelace!</strong> and <code>[[greeting]]</code>.</p>', $html, 'Inline, and literal in code spans.');
        self::assertStringContainsString("\n<strong>Hello, Grace!</strong>\n", $html, 'Alone in a paragraph, it replaces the paragraph.');
        self::assertStringContainsString('<p>[[unknown x=1]]</p>', $html, 'Unknown shortcodes stay as written.');
        self::assertStringContainsString("aria-label=\"Code 1\"><code>[[greeting]]\n</code></pre>", $html, 'Literal in code blocks.');
    }

    public function testShortcodesWithABody(): void
    {
        $html = $this->markdown("Before\n\n[[box]]\n- **One**\n- Two [[greeting]]\n[[/box]]\n\nAfter");

        self::assertMatchesRegularExpression('#<p>Before</p>\s*<aside><ul>\s*<li><strong>One</strong></li>\s*<li>Two <strong>Hello, world!</strong></li>\s*</ul>\s*</aside>\s*<p>After</p>#', $html, 'The body is Markdown, a block of its own, with its own shortcodes; and replaces the paragraph.');
    }

    public function testShortcodesWithABodyThatDontPair(): void
    {
        // A closing line alone stays as written; an opening line alone is a shortcode without a body.
        self::assertStringContainsString('<p>[[/box]]</p>', $this->markdown("Text\n\n[[/box]]"));
        self::assertStringContainsString('<aside></aside>', $this->markdown("[[box]]\n\nText"));

        // Lines pair as brackets do: the inner pair closes first, and the opening line left is one without a body.
        $html = $this->markdown("[[box]]\nouter\n\n[[box]]\ninner\n[[/box]]");
        self::assertSame(2, substr_count($html, '<aside'));
        self::assertStringContainsString('<aside><p>inner</p>', $html);
        self::assertStringContainsString("<p><aside></aside>\nouter</p>", $html, 'With the next line, a paragraph as any inline shortcode makes.');
        self::assertMatchesRegularExpression('#<aside>\s*<aside><p>inner</p>\s*</aside>\s*</aside>#', $this->markdown("[[box]]\n[[box]]\ninner\n[[/box]]\n[[/box]]"), 'Nested, of the same name.');

        // Inside the line, or in fenced code, it isn't one.
        self::assertStringContainsString('<p>A <aside></aside> b [[/box]] c</p>', $this->markdown('A [[box]] b [[/box]] c'), 'Not on lines of their own: no body.');
        $fenced = $this->markdown("```\n[[box]]\nx\n[[/box]]\n```");
        self::assertStringNotContainsString('<aside', $fenced);
        self::assertStringContainsString('[[/box]]', $fenced);
        $fenced = $this->markdown("[[box]]\n```\n[[/box]]\n```\n[[/box]]");
        self::assertSame(1, substr_count($fenced, '<aside'), 'A closing line in code inside the body doesn\'t close it.');
        self::assertStringContainsString('<code>[[/box]]', $fenced);

        // A profile without the shortcode leaves it all as written.
        $review = $this->formatter->render("[[box]]\nx\n[[/box]]", 'markdown', 'review');
        self::assertStringNotContainsString('<aside', $review);
        self::assertStringContainsString('[[/box]]', $review);
    }

    public function testTheBodyIsSanitisedAndNestedOnlySoDeep(): void
    {
        $html = $this->formatter->render("[[box]]\n<script>alert(1)</script> [x](javascript:alert(1))\n[[/box]]", 'html');
        $this->assertSafe($html, 'The body, in HTML');
        $this->assertSafe($this->markdown("[[box]]\n<img src=x onerror=alert(1)>\n[[/box]]"), 'The body, in Markdown');

        // Each body is text of its own, one level deeper: up to the limit, then the rest is shown as written.
        $html = $this->markdown($this->nest(10));
        self::assertSame(FormatContext::MAX_DEPTH + 1, substr_count($html, '<aside'));
        self::assertStringContainsString('[[box]]', $html);
        self::assertStringContainsString('deep', $html);
        self::assertStringNotContainsString('<script', $this->markdown($this->nest(12, '<script>alert(1)</script>')));
    }

    public function testATrustedShortcodesBodyIsSanitisedAllTheSame(): void
    {
        foreach (['markdown' => "<script>alert(1)</script>\n\n<img src=x onerror=alert(1)> [x](javascript:alert(1))", 'html' => '<p><script>alert(1)</script><img src="x" onerror="alert(1)"><a href="javascript:alert(1)">x</a></p>'] as $format => $body) {
            $html = $this->formatter->render("[[frame]]\n".$body."\n[[/frame]]", $format);

            self::assertStringContainsString('<figure class="hello-frame">', $html, 'Its own output isn\'t sanitized: it\'s trusted.');
            $this->assertSafe($html, 'A trusted shortcode\'s body, in '.$format);
        }
    }

    public function testABodyTooLongStaysAsWritten(): void
    {
        $html = $this->markdown("[[box]]\n".str_repeat('a', ShortcodeBlocks::MAX_BODY + 1)."\n[[/box]]");

        self::assertStringContainsString('[[/box]]', $html);
        self::assertStringContainsString('<aside></aside>', $html, 'The opening line alone, as a shortcode without a body.');
    }

    public function testABodyIsKeptInTheCache(): void
    {
        $compiled = $this->formatter->compile("[[box]]\n*x*\n[[/box]]", 'markdown');
        // As the render cache keeps it, an array; through JSON, so nothing but plain values survives.
        /** @var array{html: string, shortcodes: list<array{name: string, attributes: array<string, string|true>, source: string, body?: string}>, profile: string, format: string, headings: list<array{id: string, text: string, level: int}>, mark: string} $stored */
        $stored = json_decode(json_encode($compiled->toArray(), \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
        $cached = CompiledText::fromArray($stored);

        self::assertSame('*x*', $cached->shortcodes[0]->body);
        self::assertSame($this->formatter->expand($compiled), $this->formatter->expand($cached));

        // Cached by an earlier version: no body.
        $old = $compiled->toArray();
        unset($old['shortcodes'][0]['body']);
        self::assertNull(CompiledText::fromArray($old)->shortcodes[0]->body);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathological(): iterable
    {
        yield 'opening lines without end' => [str_repeat("[[box]]\n", 50_000).'[[/greeting]]'];
        yield 'pairs nested in each other, each body too long' => [str_repeat("[[box]]\n", 20_000).str_repeat("[[/box]]\n", 20_000)];
        yield 'closing lines without start' => [str_repeat("[[/box]]\n", 50_000)];
        yield 'alternating names' => [str_repeat("[[box]]\n[[greeting]]\n[[/greeting]]\n", 20_000)];
        yield 'opening, then one far closing line' => [str_repeat("[[box a=1 b=2 c=3]]\nx\n", 20_000).'[[/box]]'];
        yield 'long attribute lists' => [str_repeat('[[box'.str_repeat(' a=1', 2_000)."\n", 50).'[[/box]]'];
        yield 'long attribute lists, never closed' => [str_repeat('[[box'.str_repeat(' a="x', 2_000)."\n", 50).str_repeat('[[box'.str_repeat('    a', 2_000)." ]\n", 50).'[[/box]]'];
        yield 'fences' => [str_repeat("```\n[[box]]\n", 20_000)];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pathological')]
    public function testPathologicalTextTakesLinearTime(string $source): void
    {
        $context = new FormatContext($this->formatter->profile('content'), 'markdown', null, ['box', 'greeting']);
        $start = hrtime(true);
        ShortcodeBlocks::extract($source, $context);
        $seconds = (hrtime(true) - $start) / 1e9;

        // Quadratic work on these inputs takes minutes; linear takes milliseconds.
        self::assertLessThan(1.0, $seconds, \sprintf('%d bytes took %.2f s.', \strlen($source), $seconds));
    }

    private function nest(int $levels, string $text = 'deep'): string
    {
        for ($i = 0; $i < $levels; ++$i) {
            $text = "[[box]]\n".$text."\n[[/box]]";
        }

        return $text;
    }

    public function testShortcodeOutputIsSanitisedUnlessTrusted(): void
    {
        self::assertSame('Hi <strong>Hello, world!</strong>', trim(strip_tags($this->markdown('Hi [[greeting evil]]'), '<strong>')));
        self::assertStringNotContainsString('<script', $this->markdown('Hi [[greeting evil]]'));
        self::assertStringContainsString('<iframe src="https://video.example/abc"></iframe>', $this->markdown('[[embed id=abc]]'));
    }

    public function testPlaceholdersCantBeForgedOrPlacedInAttributes(): void
    {
        $forged = $this->formatter->compile("Hi \u{E000}0\u{E001} [[greeting]]", 'markdown');
        self::assertCount(1, $forged->shortcodes);
        self::assertSame('<p>Hi 0 <strong>Hello, world!</strong></p>', trim($this->formatter->expand($forged)));

        // Character references decode to the markers after the source is cleaned: in Markdown, and in its raw HTML
        foreach (['Hi &#xE000;0&#xE001; [[greeting]]', 'Hi <span>&#57344;0&#57345;</span> [[greeting]]'] as $source) {
            $compiled = $this->formatter->compile($source, 'markdown');
            $expanded = $this->formatter->expand($compiled);
            self::assertSame(1, substr_count($expanded, 'Hello, world!'), $source.': the one shortcode, rendered once.');
            self::assertStringNotContainsString(FormatContext::PLACEHOLDER_START, $expanded, $source);
            self::assertStringNotContainsString(FormatContext::PLACEHOLDER_START, $compiled->htmlWithoutShortcodes(), $source);
            self::assertSame($expanded, $this->formatter->expand(CompiledText::fromArray($compiled->toArray())), $source.': the same from the cache.');
        }

        $html = $this->formatter->render('<a href="/x" title="[[embed id=1]]">link</a>', 'html');
        self::assertSame('<a href="/x" title="">link</a>', $html, 'Output can\'t break out of an attribute.');
    }

    public function testShortcodesRunOnEveryExpansion(): void
    {
        // @phpstan-ignore symfonyContainer.serviceNotFound (the fixture extension only runs in tests)
        $greeting = self::getContainer()->get(GreetingShortcode::class);
        self::assertInstanceOf(GreetingShortcode::class, $greeting);
        $compiled = $this->formatter->compile('[[greeting]] [[greeting]]', 'markdown');
        $before = $greeting->renders;

        $this->formatter->expand($compiled);
        $this->formatter->expand($compiled);

        self::assertSame($before + 4, $greeting->renders);
    }

    public function testFailingShortcodesAreLoggedOutsideDebugMode(): void
    {
        $container = self::getContainer();
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $replacements = [];

                foreach ($context as $key => $value) {
                    $replacements['{'.$key.'}'] = \is_string($value) ? $value : '';
                }

                $this->messages[] = strtr((string) $message, $replacements);
            }
        };
        $services = new readonly class($container) implements ContainerInterface {
            public function __construct(private \Symfony\Component\DependencyInjection\ContainerInterface $container)
            {
            }

            public function get(string $id): mixed
            {
                return $this->container->get($id);
            }

            public function has(string $id): bool
            {
                return $this->container->has($id);
            }
        };
        /** @var array{formats: array<string, array{class: string, owner: string}>, profiles: array<string, array<string, mixed>>, shortcodes: array<string, array{class: string, trusted: bool, owner: string}>, commonmark: list<array{class: string, profiles: ?list<string>, owner: string}>, pre: list<array{class: string, profiles: ?list<string>, owner: string}>, post: list<array{class: string, profiles: ?list<string>, owner: string}>} $config */
        $config = $container->getParameter(Formatter::PARAMETER);

        $html = new Formatter($config, $services, $logger, debug: false)->render('A [[greeting fail]] B', 'markdown');

        self::assertSame('<p>A  B</p>', trim($html));
        self::assertSame(['The shortcode [[greeting fail]] failed: The greeting failed.'], $logger->messages);
    }

    public function testTheCommentProfileAllowsBasicMarkupOnly(): void
    {
        $html = $this->formatter->render("## Title\n\n**Bold** [link](https://example.com) ![img](https://example.com/a.png) [[greeting]]", 'markdown', 'comment');

        self::assertStringContainsString('Title', $html);
        self::assertStringNotContainsString('<h2', $html);
        self::assertStringContainsString('<strong>Bold</strong>', $html);
        self::assertStringContainsString('<a href="https://example.com" rel="nofollow ugc">link</a>', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('[[greeting]]', $html, 'The profile allows no shortcodes.');

        $this->expectException(UnknownFormatException::class);
        $this->expectExceptionMessageIsOrContains('The "comment" profile doesn\'t allow the format "html". Use one of: markdown, text.');
        $this->formatter->render('<p>x</p>', 'html', 'comment');
    }

    public function testExtensionProfilesAndProcessors(): void
    {
        $content = $this->markdown(":wave: ![a](/a.png) Note[^1]\n\n[^1]: The note.");
        self::assertStringContainsString('👋', $content, 'Pre-processors run for every profile.');
        self::assertStringContainsString('<img loading="lazy" src="/a.png" alt="a">', $content, 'This post-processor only runs for "content".');
        self::assertStringContainsString('The note.', $content);
        self::assertStringContainsString('role="note"', $content, 'Footnotes only run for "content", where each is set beside its reference.');

        $review = $this->formatter->render(':wave: [[greeting]] [[embed id=1]] Note[^1]', 'markdown', 'review');
        self::assertSame('<p>👋 <strong>Hello, world!</strong> [[embed id&#61;1]] Note[^1]</p>', trim($review));
    }

    public function testHeadingsGetALinkBesideThemNotInThem(): void
    {
        $html = $this->markdown("## How it works\n\nText.\n\n### Content");

        self::assertStringContainsString('<div class="quire-heading-row"><h2 id="h-how-it-works">How it works</h2><a class="quire-heading-anchor" href="#h-how-it-works" aria-label="Link to the section “How it works”">#</a></div>', $html);
        self::assertStringContainsString('<h3 id="h-content">Content</h3>', $html, 'A heading "Content" never takes a theme\'s id "content".');
    }

    public function testFootnotesAreSetBesideTheirFirstReference(): void
    {
        $html = $this->markdown("First.[^a] Second.[^b] Again.[^a]\n\n[^a]: Note *A*.\n\n    Its second paragraph.\n\n[^b]: Note B, voilà.");

        self::assertStringNotContainsString('doc-endnotes', $html, 'No list of notes at the end.');
        self::assertStringContainsString('First.<sup><a href="#fn-a" aria-label="Note 1" id="fnref-1">1</a></sup><span class="quire-footnote" id="fn-a" role="note" tabindex="-1"><b><span class="visually-hidden">Note </span>1</b> Note <em>A</em>.', $html);
        self::assertStringContainsString('Its second paragraph. <a class="quire-footnote-back" href="#fnref-1"><span aria-hidden="true">↩</span><span class="visually-hidden">Back to the text</span></a></span>', $html, 'Its paragraphs read on one line, without CommonMark\'s back-links: one of its own, to the reference focus came from.');
        self::assertStringContainsString('<span class="quire-footnote" id="fn-b" role="note" tabindex="-1"><b><span class="visually-hidden">Note </span>2</b> Note B, voilà. <a class="quire-footnote-back" href="#fnref-2">', $html, 'The text is cut by characters, never bytes.');
        self::assertStringContainsString('Again.<sup><a href="#fn-a" aria-label="Note 1">1</a></sup></p>', $html, 'A second reference links to the note, once.');
        self::assertSame(1, substr_count($html, 'id="fn-a"'));
    }

    public function testFootnotesNeverInVisitorsComments(): void
    {
        $html = $this->formatter->render("Hi.[^1]\n\n[^1]: A note.", 'markdown', 'comment');

        self::assertStringNotContainsString('quire-footnote', $html);
        self::assertStringNotContainsString('role=', $html, 'Visitors\' text gets none of the structure.');
    }

    public function testTablesTellThemesWhatTheyHoldNotHowToLookOrSoundAsAnything(): void
    {
        $html = $this->markdown("## Round 1 results\n\n| Date | Home | Score | Away | Crowd |\n|---|---|---|---|---|\n| Fri, Mar 19 | FC Harbour | 2–1 | Northside | 3,960 |\n| Sat, Mar 20 | Moor Lane | 0-0 | Crown Park | 2,140 |");

        self::assertStringContainsString('<div class="quire-table" role="region" tabindex="0" aria-labelledby="h-round-1-results"><table role="table" data-columns="5">', $html, 'A wide table scrolls by keyboard, named by its heading.');
        self::assertStringContainsString('<th role="columnheader" scope="col">Date</th>', $html);
        self::assertStringContainsString('<th scope="row" role="rowheader" data-label="Date">Fri, Mar 19</th>', $html, 'The first cell names its row.');
        self::assertStringContainsString('<td role="cell" data-label="Score" data-kind="pair">2–1</td>', $html);
        self::assertStringContainsString('<td role="cell" data-label="Crowd" data-kind="num">3,960</td>', $html);
        self::assertStringContainsString('<th role="columnheader" scope="col" data-kind="num">Crowd</th>', $html);
        self::assertStringContainsString('<td role="cell" data-label="Home">FC Harbour</td>', $html, 'Text columns get no kind.');

        self::assertStringContainsString('aria-label="Table 1"', $this->markdown("| a | b |\n|---|---|\n| x | y |"), 'A table without a heading before it is named by its number.');
    }

    public function testCodeBlocksAreNamedRegionsThatScrollByKeyboard(): void
    {
        self::assertStringContainsString('<pre role="region" tabindex="0" aria-label="Code 1: php"><code class="language-php">', $this->markdown("```php\necho 1;\n```"));
        self::assertStringContainsString('<pre role="region" tabindex="0" aria-label="Code 1"><code>', $this->markdown('    indented'));
    }

    public function testNoTwoCodeBlocksShareAName(): void
    {
        $html = $this->markdown("```bash\nls\n```\n\nText.\n\n```bash\npwd\n```\n\n    indented");

        preg_match_all('/<pre [^>]*aria-label="([^"]*)"/', $html, $names);
        self::assertSame(['Code 1: bash', 'Code 2: bash', 'Code 3'], $names[1], 'Numbered in page order, as tables are, so each region has its own name.');
    }

    public function testTheHeadingsComeWithTheRenderNamedAsAReaderReadsThem(): void
    {
        $compiled = $this->formatter->compile("## Results[^1]\n\nText.\n\n### Group A\n\n[^1]: Provisional.", 'markdown', 'content');

        self::assertSame([['id' => 'h-results', 'text' => 'Results', 'level' => 2], ['id' => 'h-group-a', 'text' => 'Group A', 'level' => 3]], $compiled->headings, 'Without the footnote\'s number or its hidden "Note".');
        self::assertStringContainsString('aria-label="Link to the section “Results”"', $compiled->html);
        self::assertSame($compiled->headings, CompiledText::fromArray($compiled->toArray())->headings, 'Cached with the render.');
    }

    public function testAnExcerptHasOnlyTheWordsAReaderReads(): void
    {
        $renderer = self::getContainer()->get(\Quire\Content\ContentRenderer::class);
        $item = new \Quire\Content\Content('01a1ef40-0000-7000-8000-000000000001', 'post', 'published', 'en', null, 'T', 't', '/t', null, 0, null, "## Results\n\nTwo goals.[^1]\n\n[^1]: A note.", 'markdown', [], null, 1, new \DateTimeImmutable(), new \DateTimeImmutable(), new \DateTimeImmutable(), null);

        self::assertSame('Results Two goals.', $renderer->excerpt($item), 'No "#" beside the heading, no note, no "Note 1".');
    }

    public function testAnExcerptIsTheProseNotTheTablesCodeOrImageLinks(): void
    {
        $renderer = self::getContainer()->get(\Quire\Content\ContentRenderer::class);
        $item = static fn (string $body): \Quire\Content\Content => new \Quire\Content\Content('01a1ef40-0000-7000-8000-000000000002', 'post', 'published', 'en', null, 'T', 't', '/t', null, 0, null, $body, 'markdown', [], null, 1, new \DateTimeImmutable(), new \DateTimeImmutable(), new \DateTimeImmutable(), null);

        self::assertSame('The groups after round 3. Westgate lead.', $renderer->excerpt($item("The groups after round 3.\n\n| Team | Pts |\n|---|---|\n| Westgate | 9 |\n| Ashford | 3 |\n\nWestgate lead.")), 'Not "Team Pts Westgate 9 Ashford 3".');
        self::assertSame('Photos from the opening. It seats 2,000.', $renderer->excerpt($item("Photos from the opening.\n\n![The new stand](https://images.example.org/stand.jpg)\n\nIt seats 2,000.")), 'Not "View the image on images.example.org".');
        self::assertSame('Here is the new stand from the pitch.', $renderer->excerpt($item('Here is ![the new stand](https://images.example.org/stand.jpg) from the pitch.')), 'An image within a sentence keeps its description.');
        self::assertSame('Run it:', $renderer->excerpt($item("Run it:\n\n```sh\nbin/console quire:about\n```")), 'No code.');
        self::assertSame('Team Pts Westgate 9', $renderer->excerpt($item("| Team | Pts |\n|---|---|\n| Westgate | 9 |")), 'A table alone still says something.');
    }

    public function testTaskListBoxesAreAStateNamedInTheItemsLanguage(): void
    {
        $html = $this->markdown("- [x] Tickets on sale\n- [ ] Group D venue");
        $page = new \Symfony\Component\DomCrawler\Crawler($html);

        self::assertSame(['Done', 'Still to come'], $page->filter('li > input[type=checkbox][disabled]')->each(static fn (\Symfony\Component\DomCrawler\Crawler $box): string => (string) $box->attr('aria-label')), 'A box without a name fails WCAG 4.1.2.');
        self::assertSame(['done', 'open'], $page->filter('li[data-task]')->each(static fn (\Symfony\Component\DomCrawler\Crawler $item): string => (string) $item->attr('data-task')));
        self::assertSame(['Done', 'Still to come'], $page->filter('li[data-task]')->each(static fn (\Symfony\Component\DomCrawler\Crawler $item): string => (string) $item->attr('data-state')), 'For the theme to write, out of the text.');

        // The text after the box is one element, a note read in place included; sub-tasks stay outside it
        $html = $this->markdown("- [ ] Test the scoreboard[^1]\n  - [x] Order a new one\n\n[^1]: It was replaced in March.");
        $page = new \Symfony\Component\DomCrawler\Crawler($html);
        $text = $page->filter('li[data-task="open"] > .quire-task-text');
        self::assertCount(1, $text);
        self::assertCount(1, $text->filter('sup a[href^="#fn-"]'), 'The note\'s reference is in the text.');
        self::assertCount(1, $text->filter('.quire-footnote'), 'The note is in the text, read in place on narrow screens.');
        self::assertCount(1, $page->filter('li[data-task="open"] > ul > li[data-task="done"] > .quire-task-text'), 'A sub-task is its own item, outside the text.');
    }

    public function testAnAuthorsMarkupCantPassForTheRenderersOrTakeItsIds(): void
    {
        // Forged footnotes and headings, an id the renderer or a script uses, and roles
        $html = $this->formatter->render('<p>x<sup id="fnref-1"><a href="#fn-1" role="doc-noteref">1</a></sup> <a href="#top">top</a></p><div role="doc-endnotes"><ol><li id="fn-1" role="doc-endnote">Forged.</li></ol></div><h2 id="h-x">X</h2><p id="quire-consent-state" role="alert">Hi</p>', 'html');

        self::assertStringNotContainsString('class="quire-footnote"', $html, 'Author HTML isn\'t taken for footnotes.');
        self::assertStringNotContainsString('quire-heading-row', $html, 'Nor for the renderer\'s headings.');
        self::assertStringNotContainsString('role=', $html, 'The author\'s roles are dropped.');
        self::assertStringContainsString('<li id="u-fn-1">Forged.</li>', $html);
        self::assertStringContainsString('<h2 id="u-h-x">X</h2>', $html);
        self::assertStringContainsString('id="u-quire-consent-state"', $html, 'No author id can be one a script looks up.');
        self::assertStringContainsString('<a href="#u-top">top</a>', $html, 'Links to the author\'s ids follow them.');

        // The renderer's own ids are marked with a secret: none of an author's, in any form, passes for one
        $forged = $this->formatter->render('<h2 id="&#xE002;h-x">A</h2><h3 id="&#57346;h-y">B</h3><h4 id="&#x0000E002;h-z">C</h4><p><sup><a href="#&#xE002fn-1">1</a></sup></p><ol><li id="&#57346fn-1">Forged.</li></ol>', 'html');
        self::assertStringNotContainsString('quire-heading-row', $forged);
        self::assertStringNotContainsString('class="quire-footnote"', $forged);
        self::assertDoesNotMatchRegularExpression('/id="(?!u-)/', $forged, 'Every author id is in the u- namespace: '.$forged);

        $mark = self::getContainer()->get(StructureMark::class)->value;
        self::assertMatchesRegularExpression('/^q[0-9a-f]{32}q$/', $mark);
        self::assertStringNotContainsString($mark, $this->markdown("## Heading\n\nText.[^1]\n\n[^1]: Note."), 'The secret never reaches the output.');
    }

    public function testTheStructureIsAddedAfterTheSanitiserNeverFromTheAuthorsMarkup(): void
    {
        $html = $this->formatter->render('<h2 id="h-x" onclick="x()">X</h2><table><tr><td data-kind="evil" onmouseover="x()">1</td></tr></table><a role="doc-noteref" href="javascript:x()">1</a>', 'html');

        $this->assertSafe($html, 'html');
        self::assertStringNotContainsString('evil', $html);
        self::assertStringNotContainsString('javascript:', $html);
    }

    public function testAnImageThePolicyBlocksIsALinkToItNotABrokenPicture(): void
    {
        $alone = $this->markdown('![The stage](https://tournament.example/stage.jpg)');

        self::assertStringNotContainsString('<img', $alone);
        self::assertStringContainsString('<figure class="quire-ext-image"><span class="quire-ext-image__icon" aria-hidden="true"></span><p class="quire-ext-image__alt">The stage</p> <p class="quire-ext-image__why">This image is on tournament.example, and this site shows only its own images.</p> <p><a href="https://tournament.example/stage.jpg" rel="noopener noreferrer">View the image on tournament.example</a></p></figure>', $alone);

        $inText = $this->markdown('Look: ![a cup](https://other.example/cup.png) here.');
        self::assertStringContainsString('Look: <span class="quire-ext-image">', $inText, 'In text, it stays inline.');

        self::assertStringContainsString('<img loading="lazy" src="/media/own.png" alt="ours">', $this->markdown('![ours](/media/own.png)'), 'The site\'s own images are left alone.');
    }

    public function testText(): void
    {
        self::assertSame("<p>Hello &lt;b&gt;you&lt;/b&gt;<br>\nsecond line</p>\n<p>New paragraph <strong>Hello, &#34;Ada&#34;!</strong></p>\n", $this->formatter->render("Hello <b>you</b>\nsecond line\n\n\nNew paragraph [[greeting name='\"Ada\"']]", 'text'));
    }

    /**
     * Parses the HTML as a browser would and checks what it would run: elements, event handlers, URLs.
     * (Escaped text, such as "&lt;script&gt;", is harmless and allowed.).
     */
    private function assertSafe(string $html, string $where): void
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, \LIBXML_NOERROR);

        foreach ($document->querySelectorAll('*') as $element) {
            $name = strtolower($element->localName);
            self::assertNotContains($name, ['script', 'style', 'svg', 'math', 'iframe', 'object', 'embed', 'form', 'button', 'textarea', 'select', 'link', 'meta', 'base'], \sprintf('%s: <%s> survived in %s', $where, $name, $html));

            foreach ($element->attributes as $attribute) {
                $attributeName = strtolower($attribute->localName);
                self::assertStringStartsNotWith('on', $attributeName, \sprintf('%s: %s="…" survived in %s', $where, $attributeName, $html));
                self::assertNotSame('style', $attributeName, \sprintf('%s: style="…" survived in %s', $where, $html));

                if (\in_array($attributeName, ['href', 'src', 'action', 'formaction', 'xlink:href'], true)) {
                    self::assertDoesNotMatchRegularExpression('/^\s*(javascript|data|vbscript):/i', $attribute->value, \sprintf('%s: %s="%s" survived', $where, $attributeName, $attribute->value));
                }
            }
        }
    }

    private function markdown(string $source): string
    {
        return $this->formatter->render($source, 'markdown');
    }
}
