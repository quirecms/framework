<?php

declare(strict_types=1);

namespace App\Tests\Acceptance;

use PHPUnit\Framework\Attributes\DataProvider;
use Quire\Testing\AdminTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The homepage as visitors get it, and what the admin says about it: one decides both, so they agree.
 */
final class HomepageStatementTest extends AdminTestCase
{
    #[\Override]
    protected static ?string $theme = 'quire-theme-default';

    private const string DONT_SEE = 'Visitors don\'t see your homepage: ';

    /**
     * @return iterable<string, array{array<string, string|null>, ?string}>
     */
    public static function homepages(): iterable
    {
        yield 'a list' => [['site.homepage' => 'listing'], null];
        yield 'an edition' => [['site.homepage' => 'edition'], null];
        yield 'a list of a type that\'s gone' => [['site.homepage' => 'listing', 'site.homepage_listing' => 'gone'], 'the kind of content it lists isn\'t there.'];
        yield 'an edition of a type that\'s gone' => [['site.homepage' => 'edition', 'site.homepage_listing' => 'gone'], 'the kind of content it lists isn\'t there.'];
        yield 'an edition whose list has no address' => [['site.homepage' => 'edition', 'quire.listings.post' => null], 'it\'s an edition, and the whole list has no address.'];
        yield 'a page that\'s gone' => [['site.homepage' => 'page', 'site.homepage_page' => '0198c0de-0000-7000-8000-000000000000'], 'the page it shows isn\'t published.'];
        yield 'no page' => [['site.homepage' => 'page'], 'the page it shows isn\'t published.'];
        yield 'a route that\'s gone' => [['site.homepage' => 'route', 'site.homepage_route' => 'acme_gone'], 'the extension\'s page it shows isn\'t there.'];
        yield 'the homepage itself' => [['site.homepage' => 'route', 'site.homepage_route' => 'quire_home'], 'the extension\'s page it shows isn\'t there.'];
        yield 'no route' => [['site.homepage' => 'route'], 'the extension\'s page it shows isn\'t there.'];
    }

    /**
     * @param array<string, string|null> $settings As stored: some are refused now, and were set before, e.g. an extension left
     */
    #[DataProvider('homepages')]
    public function testVisitorsAndTheAdminAgree(array $settings, ?string $problem): void
    {
        foreach ($settings as $key => $value) {
            $this->connection()->executeStatement('INSERT INTO quire.setting (name, value, updated_at) VALUES (?, ?, now()) ON CONFLICT (name) DO UPDATE SET value = EXCLUDED.value', [$key, json_encode($value, \JSON_THROW_ON_ERROR)]);
        }

        $h1 = $this->client->request('GET', '/')->filter('h1')->each(static fn (Crawler $h): string => $h->text());
        self::assertResponseIsSuccessful();
        self::assertSame(null !== $problem, \in_array('Hello Quire', $h1, true), implode(', ', $h1));

        $this->signIn('admin');
        $now = $this->client->request('GET', '/admin/settings')->filter('.site-now')->text();
        self::assertResponseIsSuccessful();

        if (null === $problem) {
            self::assertStringNotContainsString('homepage', $now);
        } else {
            self::assertStringContainsString(self::DONT_SEE.$problem, $now);
        }
    }
}
