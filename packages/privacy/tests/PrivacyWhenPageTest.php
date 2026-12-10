<?php

declare(strict_types=1);

namespace Quire\Privacy\Tests;

/**
 * [[privacy_when]] in a page's text, through the formatter: the part for a service that runs is shown,
 * rendered like the text around it, and its "off" part isn't.
 */
final class PrivacyWhenPageTest extends PrivacyTestCase
{
    public function testAPagesTextShowsThePartForTheServicesThatRun(): void
    {
        $this->content('page', 'Privacy')->slug('privacy')->body(<<<'MD'
            Intro.

            [[privacy_when service="fixture-video"]]
            ## Videos

            The player keeps *your* volume.
            [[/privacy_when]]

            [[privacy_when service="fixture-video" off]]
            This site plays no videos.
            [[/privacy_when]]
            MD)->published()->create();

        $crawler = $this->client->request('GET', '/privacy');
        self::assertResponseIsSuccessful();
        $text = $crawler->filter('main')->text();

        self::assertCount(1, $crawler->filter('main h2:contains("Videos")'), 'Its body is the page\'s Markdown.');
        self::assertCount(1, $crawler->filter('main em:contains("your")'));
        self::assertStringNotContainsString('This site plays no videos.', $text);
        self::assertStringNotContainsString('privacy_when', $text);
    }
}
