<?php

declare(strict_types=1);

namespace App\Tests\Acceptance;

use App\Tests\Architecture\PlainTextsTest;
use Quire\Testing\AdminTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * With "Developer details" off, as it is until someone chooses, no page of the admin names what's behind it; with it
 * on, they do.
 */
final class DeveloperDetailsTest extends AdminTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-forms', 'quire-media', 'quire-seo', 'quire-search', 'quire-privacy', 'quire-analytics', 'quire-newsletter'];

    public function testNoPageNamesWhatsBehindItUntilAsked(): void
    {
        $this->signIn('admin');
        $this->settings()->set('site.title', 'Tournament News');
        $this->content('post', 'Spring draw')->body('Sixteen teams.')->create();
        $pages = $this->pages();
        self::assertGreaterThan(30, \count($pages), 'The menu\'s pages, and those they link to.');
        $found = [];

        foreach ($pages as $page => $crawler) {
            if (str_starts_with($page, '/admin/setup')) {
                // The one exception: a site that was never backed up says how to, to everyone who may set it up
                $backup = $crawler->filter('section[aria-labelledby=setup-backups] .q-command');
                self::assertSame('bin/console quire:backup', $backup->filter('.q-command__text')->text());
                $backup->each(static function (Crawler $command): void {
                    $node = $command->getNode(0);

                    if ($node instanceof \DOMNode) {
                        $node->parentNode?->removeChild($node);
                    }
                });
            }

            foreach (PlainTextsTest::TECHNICAL as $what => $pattern) {
                if (1 === preg_match($pattern, $this->readable($crawler), $match)) {
                    $found[] = $page.': '.$what.', '.$match[0];
                }
            }

            self::assertCount(0, $crawler->filter('.q-technical, .q-command'), $page);
        }

        self::assertSame([], $found);
    }

    public function testWithItOnThePagesNameIt(): void
    {
        $this->showDeveloperDetails($this->signIn('admin'));

        foreach (['/admin/settings/site' => 'site.title · QUIRE_SETTING__SITE__TITLE', '/admin/extensions' => 'quire-forms · quire/forms', '/admin/setup' => 'DEFAULT_URI', '/admin/roles' => 'editor'] as $page => $name) {
            self::assertContains($name, $this->client->request('GET', $page)->filter('.q-technical')->each(static fn (Crawler $names): string => $names->text()), $page);
        }
    }

    public function testAnExtensionAnotherNeedsSaysSoByName(): void
    {
        $this->signIn('admin');
        $row = $this->client->request('GET', '/admin/extensions')->filter('[data-extension="quire-privacy"]');

        self::assertStringContainsString('Needed by Analytics', $row->text());
        self::assertCount(0, $row->filter('a.q-btn'));
    }

    /**
     * Every page of the menu, and each admin page those link to.
     *
     * @return array<string, Crawler>
     */
    private function pages(): array
    {
        $pages = [];
        $next = ['/admin', '/admin/preferences', '/admin/settings/site', '/admin/settings/users'];

        for ($depth = 0; $depth < 3 && [] !== $next; ++$depth) {
            $links = [];

            foreach (array_diff($next, array_keys($pages)) as $page) {
                $crawler = $this->client->request('GET', $page);

                // A protected page refuses in words, and says nothing technical either; a download has no words.
                if (!str_starts_with((string) $this->client->getResponse()->headers->get('Content-Type'), 'text/html')) {
                    continue;
                }

                self::assertLessThan(500, $this->client->getResponse()->getStatusCode(), $page);
                $pages[$page] = $crawler;
                $links = [...$links, ...$crawler->filter('a[href^="/admin"]')->each(static fn (Crawler $a): string => (string) $a->attr('href'))];
            }

            // One page of each kind: the same list by other filters, or another user, says nothing new.
            $next = [];

            foreach (array_unique($links) as $link) {
                $next[(string) preg_replace('/\?.*$|[0-9a-f]{8}-[0-9a-f-]{27}/', '', $link)] ??= $link;
            }
        }

        return $pages;
    }

    /**
     * What's read on the page, seen or heard.
     */
    private function readable(Crawler $page): string
    {
        $said = $page->filter('[title], [aria-label], [placeholder]')->each(static fn (Crawler $node): string => implode(' ', [$node->attr('title'), $node->attr('aria-label'), $node->attr('placeholder')]));

        return implode("\n", [...$page->filterXPath('//body//text()[not(ancestor::script or ancestor::style or ancestor::textarea)]')->each(static fn (Crawler $text): string => (string) $text->getNode(0)?->textContent), ...$said]);
    }
}
