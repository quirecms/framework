<?php

declare(strict_types=1);

namespace Quire\Privacy\Tests;

use Quire\Privacy\ConsentLog;
use Quire\Privacy\PrivacySettings;
use Quire\Privacy\Services;
use Quire\Testing\AdminTestCase;
use Quire\Testing\TestInstallation;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The owner's "Privacy and cookies": what visitors see, the services they're asked about with their
 * answers, necessary services that reach other sites listed apart, a preview, and a visitor's choices.
 */
final class PrivacyAdminTest extends AdminTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-privacy', 'quire-fixture-video'];

    #[\Override]
    protected static ?string $theme = 'quire-theme-default';

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testOnlyThoseAllowedSeeIt(): void
    {
        $this->signIn('editor');
        $refused = $this->client->request('GET', '/admin/privacy')->filter('.refused')->text();

        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('Managing privacy and cookies takes the right to do so. It needs “Manage privacy and cookies”. Someone with the role Admin can give it to you.', $refused);
    }

    public function testItSaysWhatVisitorsSee(): void
    {
        $page = $this->page();

        $now = $this->now($page);

        self::assertStringContainsString('Needs attention: Test mode:', $now[0], 'What\'s wrong is first. Tests run outside production.');
        self::assertStringContainsString('Needs attention: No privacy notice is linked', $now[1]);
        self::assertStringContainsString('Visitors see a cookie banner: 2 services need their consent.', $now[2]);
        self::assertStringContainsString('The banner asks about Fixture Fonts (Preferences), Fixture Video (Marketing).', $now[3]);
        self::assertCount(0, $page->filter('.site-now__action'), 'No button that leads to the page it\'s on.');

        $this->setSetting(PrivacySettings::PRIVACY_PAGE, '/privacy');
        self::assertStringNotContainsString('No privacy notice', implode(' ', $this->now($this->page())));

        // The overview has the banner only
        $overview = implode(' ', $this->now($this->client->request('GET', '/admin/settings')));
        self::assertStringContainsString('Visitors see a cookie banner', $overview);
        self::assertStringNotContainsString('The banner asks about', $overview);
    }

    public function testNecessaryServicesThatReachOtherSitesAreListedApartToCheck(): void
    {
        $page = $this->page();
        $necessary = $page->filter('section[aria-labelledby=privacy-necessary] tbody tr');
        $asked = $page->filter('section[aria-labelledby=privacy-services] tbody tr');

        self::assertSame(['Fixture Spam Check'], $necessary->each(static fn (Crawler $row): string => $row->filter('td')->first()->text()));
        self::assertStringContainsString('https://spam-check.example', $necessary->text());
        self::assertSame('Fixture Video', $necessary->filter('td')->eq(2)->text(), 'Who declared it, to tell.');
        self::assertSame(['Fixture Fonts', 'Fixture Video'], $asked->each(static fn (Crawler $row): string => $row->filter('td')->first()->text()));
    }

    public function testTheServicesShowHowVisitorsAnswered(): void
    {
        $revision = $this->service(Services::class)->get('fixture-video')?->revision() ?? self::fail('No service.');
        $this->service(ConsentLog::class)->record('11111111111111111111111111111111', ['fixture-video' => $revision]);
        $this->service(ConsentLog::class)->record('22222222222222222222222222222222', ['fixture-video' => false, 'fixture-fonts' => false]);

        $video = $this->page()->filter('section[aria-labelledby=privacy-services] tbody tr')->reduce(static fn (Crawler $row): bool => 'Fixture Video' === $row->filter('td')->first()->text())->filter('td.q-num');

        self::assertSame(['1', '1'], $video->each(static fn (Crawler $cell): string => $cell->text()));
    }

    public function testThePreviewShowsTheBannerAndTheSettingsInTheSitesLookWithoutScripts(): void
    {
        $frames = $this->page()->filter('iframe.privacy-admin__preview');

        self::assertCount(2, $frames);

        foreach ($frames as $frame) {
            \assert($frame instanceof \DOMElement);
            self::assertSame('', $frame->getAttribute('sandbox'), 'No scripts, no same origin.');
            $document = new Crawler($frame->getAttribute('srcdoc'));
            self::assertCount(0, $document->filter('script'));
            self::assertCount(1, $document->filter('link[rel=stylesheet][href*="quire-privacy/consent-"]'));
        }

        $banner = new Crawler($frames->eq(0)->attr('srcdoc') ?? '');
        $dialog = new Crawler($frames->eq(1)->attr('srcdoc') ?? '');
        self::assertCount(1, $banner->filter('[data-consent-banner]:not([hidden])'), 'Shown, as on a first visit.');
        self::assertCount(1, $dialog->filter('dialog[open][data-consent-dialog]'));
    }

    public function testAVisitorsChoicesAreFoundByTheirId(): void
    {
        $id = 'abcdefabcdefabcdefabcdefabcdef01';
        $this->service(ConsentLog::class)->record($id, ['fixture-video' => false]);

        $choices = $this->page('?consent='.strtoupper($id))->filter('section[aria-labelledby=privacy-proof] .q-card');

        self::assertCount(1, $choices);
        self::assertStringContainsString('Fixture Video (Fixture Video Ltd): refused', $choices->text());
        self::assertStringContainsString('Fixture Fonts (Fixture Fonts Inc.): not asked', $choices->text());

        self::assertStringContainsString('No choice with this ID is kept.', $this->page('?consent=00000000000000000000000000000000')->text());
        self::assertStringContainsString('32 characters', $this->page('?consent=me@example.com')->text());
    }

    public function testItIsInTheMenuAndItsSettingsAreThere(): void
    {
        $page = $this->page();

        self::assertCount(1, $page->filter('a[href="/admin/privacy"][aria-current]'));
        self::assertSame('Settings as a form (Privacy and cookies)', $page->filter('.settings-card h2')->text());
        self::assertCount(1, $page->filter('.settings-card input[name*="log_months"]'));

        $this->client->request('GET', '/admin/settings/quire-privacy');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name*="log_months"]');
        self::assertSelectorTextContains('main', 'Settings for Privacy and cookies', 'The group\'s title, from the extension\'s own texts.');
    }

    /**
     * @return list<string> The lines of "Right now"
     */
    private function now(Crawler $page): array
    {
        return $page->filter('.site-now__text')->each(static fn (Crawler $line): string => $line->text());
    }

    private function page(string $query = ''): Crawler
    {
        $this->signIn('admin');
        $crawler = $this->client->request('GET', '/admin/privacy'.$query);
        self::assertResponseIsSuccessful();

        return $crawler;
    }
}
