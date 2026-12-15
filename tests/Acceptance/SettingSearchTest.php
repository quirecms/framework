<?php

declare(strict_types=1);

namespace App\Tests\Acceptance;

use Quire\Testing\AdminTestCase;
use Quire\Testing\TestInstallation;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Ctrl K with Quire's extensions: a setting found by the words people use for it, and set from there.
 */
final class SettingSearchTest extends AdminTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-forms', 'quire-seo', 'quire-privacy', 'quire-newsletter', 'quire-fixture-pages', 'quire-fixture-forms'];

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testSearchEnginesByWhatPeopleCallThem(): void
    {
        $this->signIn('admin');

        foreach (['how do I hide my site from google', 'sitemap', 'SEO', 'noindex'] as $words) {
            $settings = $this->found($words, 'settings');
            self::assertContains('Rules for search engines (robots.txt)', $settings, $words);
            self::assertNotContains('Site title', $settings, $words);
        }

        self::assertContains('Search engines and sharing', $this->found('SEO', 'pages'));
        self::assertContains('Banner', $this->found('cookie banner', 'settings'));
    }

    /**
     * @return list<string>
     */
    private function found(string $words, string $kind): array
    {
        return $this->client->request('GET', '/admin/find?q='.rawurlencode($words))->filter('#found-'.$kind.' + ul .intent-found__label')->each(static fn (Crawler $label): string => $label->text());
    }
}
