<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Doctrine\DBAL\Connection;
use Quire\Audit\AuditLog;
use Quire\Backup\BackupLog;
use Quire\Backup\BackupRun;
use Quire\Testing\AdminTestCase;
use Quire\User\User;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

final class DashboardTest extends AdminTestCase
{
    use ClockSensitiveTrait;

    public function testHomeSaysWhatNeedsTheUserAndHowTheWeekGoes(): void
    {
        // Who joined comes from the log, where tests that committed left people too.
        $this->connection()->executeStatement('DELETE FROM quire.audit_entry');
        $grace = $this->createUser('Grace Hopper', ['editor']);
        $ada = $this->signIn($this->createUser('Ada Lovelace', ['admin']));
        $now = self::mockTime(new \DateTimeImmutable('2026-12-09 12:00:00+00:00'))->now(); // a Wednesday, mid-day
        $soon = $now->modify('+1 hour');

        $draw = $this->content('post', 'Spring draw')->body('Sixteen teams.')->excerpt('All groups.')->published()->create();
        $this->changes($draw)->by($grace)->body("Sixteen teams.\n\nGroup D is set.")->submitted()->create();
        $venue = $this->content('post', 'Venue guide')->body('Bus 4.')->excerpt('Getting there.')->published()->create();
        $mine = $this->changes($venue)->by($ada)->body('Bus 4 or 7.')->scheduled($soon)->create();
        $this->service(Connection::class)->update('quire.content_pending_revision', ['publish_problem' => 'Someone edited the live version first.'], ['id' => $mine->id]);
        $this->content('post', 'Ticket sales')->body("Queue early.\n\n![](/queue.png)\n")->excerpt('Tickets.')->scheduled($soon)->create();
        $this->runJobs();

        $crawler = $this->client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('title', 'Home · Admin · Quire');
        self::assertMatchesRegularExpression('/^Good (morning|afternoon|evening), Ada$/', $crawler->filter('h1')->text());
        $summary = $crawler->filter('.home-head__summary')->text();
        self::assertStringStartsWith('3 things need you. Since yesterday, ', $summary);
        self::assertStringContainsString('Grace joined', $summary, 'Who joined, except the user.');
        self::assertStringNotContainsString('Ada', $summary);
        self::assertStringEndsWith('Nothing has been backed up yet: see how.', $summary, 'Only what\'s wrong with the site.');
        self::assertSame('/admin/setup#setup-backups', $crawler->selectLink('see how')->attr('href'));
        self::assertStringNotContainsString('The site is online', $summary);

        // Most pressing first: what others wait for, what failed, what's better fixed before it goes live.
        self::assertSame([
            'Grace Hopper asks you to review their changes to Spring draw',
            'Scheduled changes to Venue guide couldn’t go live at '.$soon->format('H:i'),
            'Ticket sales goes live today '.$soon->format('H:i').' with 1 thing to check',
        ], $crawler->filter('.inbox__text')->each(static fn (Crawler $text): string => $text->text()));
        self::assertSame(['Review changes “Spring draw”', 'Choose “Venue guide”', 'Fix it “Ticket sales”'], $crawler->filter('.inbox__action')->each(static fn (Crawler $a): string => $a->text()));
        self::assertCount(3, $crawler->filter('.inbox__action.q-btn--ghost'), 'None stands out over the others.');
        self::assertSame(['GH', '!', '!'], $crawler->filter('.inbox__item .q-avatar')->each(static fn (Crawler $avatar): string => $avatar->text()));
        self::assertStringContainsString('merges cleanly', $crawler->filter('.inbox__item')->first()->text());
        self::assertStringEndsWith('#checks', (string) $crawler->filter('.inbox__action')->last()->attr('href'));
        self::assertSelectorTextSame('.q-rail__badge', '3, 3 things need you.');

        // The week: what went live, and what will, on its day.
        $today = $crawler->filter('.week__day--today');
        self::assertSame('Today, 9', $today->filter('h3')->text());
        self::assertCount(7, $crawler->filter('.week__day'));
        self::assertCount(1, $today->filter('.week__link--happened')->reduce(static fn (Crawler $link): bool => str_starts_with($link->text(), 'Spring draw live · ')));
        self::assertSame(['Ticket sales Scheduled: '.$soon->format('H:i').' · 1 to check'], $today->filter('.week__link--scheduled')->reduce(static fn (Crawler $link): bool => str_starts_with($link->text(), 'Ticket'))->each(static fn (Crawler $link): string => $link->text()));

        self::assertNotContains('Ada Lovelace signed in', $crawler->filter('.latest__what')->each(static fn (Crawler $what): string => $what->text()), 'Latest leaves out signing in.');
    }

    public function testWhoRunsTheSiteSeesOnlyWhatsWrongWithIt(): void
    {
        $this->signIn('admin');
        $this->content('post', 'Hello')->published()->create();
        $this->connection()->executeStatement('DELETE FROM quire.job');
        $backups = $this->service(BackupLog::class);
        $summary = fn (): string => $this->client->request('GET', '/admin')->filter('.home-head__summary')->text();

        $backups->record(new BackupRun(new \DateTimeImmutable('-1 hour'), true));
        self::assertStringNotContainsString('back', $summary(), 'A backup that worked isn\'t news.');

        $backups->record(new BackupRun(new \DateTimeImmutable('-1 minute'), false, problem: 'No space left'));
        self::assertStringContainsString('The last backup failed: see what’s wrong.', $summary());

        $this->signIn('editor');
        self::assertStringNotContainsString('backup', $summary(), 'Who can\'t do anything about it isn\'t told.');
        self::assertStringNotContainsString('online', $summary());
    }

    public function testAQuietWeekSaysSo(): void
    {
        $this->signIn($this->createUser('Ada Lovelace', ['admin']));
        $now = self::mockTime(new \DateTimeImmutable('2026-12-09 12:00:00+00:00'))->now();
        $this->content('post', 'Quiet week')->body('Text.')->excerpt('Quiet.')->published($now->modify('-20 days'))->create();

        $crawler = $this->client->request('GET', '/admin');

        self::assertSelectorTextSame('.home-inbox .q-empty', 'Nothing needs you.');
        self::assertStringStartsWith('Nothing needs you.', $crawler->filter('.home-head__summary')->text());
        self::assertSelectorTextSame('.home-week .q-empty', 'Nothing went live this week, and nothing is scheduled.');
        self::assertSelectorNotExists('.week');
    }

    public function testTheSameThingDoneByTheSamePersonIsOneLineOfTheLatest(): void
    {
        $ada = $this->createUser('Ada Lovelace', ['admin']);
        $grace = $this->createUser('Grace Hopper', ['editor']);
        $this->signIn($ada);
        $this->content('post', 'Hello')->published()->create();
        $at = static fn (string $time): mixed => self::mockTime(new \DateTimeImmutable('2030-01-09 '.$time.':00+00:00'));
        $at('12:00');
        $log = $this->service(AuditLog::class);
        $trash = static fn (User $by, string $id, string $title) => $log->record('content.trashed', 'content', $id, $title, actorId: $by->id);

        $trash($ada, 'a', 'Long ago');
        $at('12:11');
        $trash($ada, 'b', 'One');
        $trash($grace, 'c', 'Hers');
        $trash($ada, 'd', 'Two');
        $at('12:20');
        $trash($ada, 'e', 'Three');
        $at('12:21');
        $log->record('content.restored', 'content', 'f', 'Same', actorId: $ada->id);
        $log->record('content.restored', 'content', 'f', 'Same', actorId: $ada->id);

        $crawler = $this->client->request('GET', '/admin');

        self::assertSame([
            'Restored “Same” from the trash',
            'Moved “Three” to the trash and 2 more',
            'Moved “Hers” to the trash',
            'Moved “Long ago” to the trash',
        ], \array_slice($crawler->filter('.latest__what')->each(static fn (Crawler $what): string => $what->text()), 0, 4));
        self::assertSame('/admin/audit?actor='.$ada->id, $crawler->filter('.latest__what a')->first()->attr('href'), 'Several: what they did.');
    }

    public function testWhatGoesLiveAfterMidnightSaysItsDay(): void
    {
        $this->signIn($this->createUser('Ada Lovelace', ['admin']));
        $now = self::mockTime(new \DateTimeImmutable('2026-12-09 23:30:00+00:00'))->now();

        foreach (['Tonight' => '+15 minutes', 'Tomorrow' => '+1 hour'] as $title => $later) {
            $this->content('post', $title)->body("Text.\n\n![](/{$title}.png)\n")->excerpt($title.'.')->scheduled($now->modify($later))->create();
        }

        $crawler = $this->client->request('GET', '/admin');

        self::assertSame([
            'Tonight goes live today 23:45 with 1 thing to check',
            'Tomorrow goes live Thu 00:30 with 1 thing to check',
        ], $crawler->filter('.inbox__text')->each(static fn (Crawler $text): string => $text->text()));
    }

    public function testADayNamesThreeAndTheCalendarHasTheOthers(): void
    {
        $this->signIn($this->createUser('Ada Lovelace', ['admin']));
        $now = self::mockTime(new \DateTimeImmutable('2026-12-09 12:00:00+00:00'))->now();

        foreach (['Draw', 'Recap', 'Ceremony', 'Venues', 'Hosts'] as $hour => $title) {
            $this->content('post', $title)->body('Text.')->excerpt($title.'.')->published($now->modify('0'.$hour.':00'))->create();
        }

        $this->content('post', 'Three')->body('Text.')->published($now->modify('-1 day 10:00'))->create();
        $crawler = $this->client->request('GET', '/admin');
        $days = $crawler->filter('.week__day')->each(static fn (Crawler $day): array => [
            $day->filter('.week__name')->text(),
            ...$day->filter('.week__items li')->each(static fn (Crawler $item): string => $item->text()),
        ]);

        self::assertSame([
            ['Mon 7'],
            ['Tue 8', 'Three live · 10:00'],
            ['Today, 9', 'Draw live · 00:00', 'Recap live · 01:00', 'Ceremony live · 02:00', '2 more (Today, 9)'],
            ['Thu 10'], ['Fri 11'], ['Sat 12'], ['Sun 13'],
        ], $days);
        self::assertSame('/admin/content/post?mode=calendar&month=2026-12', $crawler->filter('.week__more')->attr('href'));
        self::assertCount(5, $crawler->filter('.week__day--none'));
    }

    public function testANewSiteStartsWithItsFirstSteps(): void
    {
        $this->signIn('admin');
        $crawler = $this->client->request('GET', '/admin');

        self::assertSelectorTextSame('h1', 'Welcome to your new site, Admin');
        self::assertSame(['Name your site', 'Write your first post', 'Invite someone to help', 'Choose a look'], $crawler->filter('.first-steps__title')->each(static fn (Crawler $title): string => $title->text()));
        self::assertSelectorNotExists('.home-week');

        $this->setSetting('site.title', 'Tournament News');
        $crawler = $this->client->request('GET', '/admin');
        self::assertSelectorTextSame('.first-steps .q-meta', '1 of 4 done');
        self::assertSame('Done: Name your site', $crawler->filter('.first-steps__step--done .first-steps__title')->text());
        self::assertSame('Start writing', $crawler->filter('.first-steps a.q-btn:not(.q-btn--ghost)')->text(), 'The next step stands out.');

        // Once something is live, Home is about the site, and names the next step that's left.
        $this->content('post', 'Hello')->published()->create();
        $this->client->request('GET', '/admin');
        self::assertSelectorExists('.home-week');
        self::assertSelectorNotExists('.first-steps');
        self::assertSelectorTextSame('.home-head__steps', '2 steps left. Next: Invite someone to help');
        self::assertSelectorExists('.home-head__steps a[href]');
    }

    public function testThePageIsAccessibleWithoutJavaScript(): void
    {
        $this->signIn('editor');
        $crawler = $this->client->request('GET', '/admin');

        self::assertSame('q-skip', $crawler->filter('body a')->first()->attr('class'), 'The first link skips to the content.');
        self::assertSelectorExists('main#main');
        self::assertSelectorExists('nav.q-rail[aria-label="Admin menu"]');
        self::assertSelectorExists('html[lang=en]');
        self::assertSelectorTextSame('.q-account .q-menu__label', 'Editor');
        self::assertSelectorExists('.q-account summary[aria-label="E, account of Editor"]', 'Its name says what it shows.');
        self::assertSelectorExists('.q-account a[href^="/logout"]');
    }

    public function testThePagesLoadTurboAndStimulusFromTheSitesDownloads(): void
    {
        $this->signIn('editor');
        $crawler = $this->client->request('GET', '/admin');

        $importmap = json_decode($crawler->filter('script[type=importmap]')->text(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($importmap);
        self::assertIsArray($importmap['imports'] ?? null);

        foreach (['@hotwired/turbo', '@hotwired/stimulus'] as $package) {
            self::assertIsString($importmap['imports'][$package] ?? null);
            self::assertStringStartsWith('/assets/vendor/'.$package.'/', $importmap['imports'][$package], 'Downloaded into the site, not copied into the extension.');
        }

        self::assertSelectorExists('link[rel=modulepreload][href^="/assets/vendor/@hotwired/turbo/"]');
    }

    public function testTheAdminSpeaksTheSitesLanguage(): void
    {
        $this->signIn('editor');
        $this->setSetting('site.locale', 'de');
        $this->content('post', 'Hallo')->published()->create();
        $this->client->request('GET', '/admin');

        self::assertMatchesRegularExpression('/^Guten (Morgen|Tag|Abend), Editor$/', $this->client->getCrawler()->filter('main h1')->text());
        self::assertSelectorTextSame('.home-week h2', 'Diese Woche');
        self::assertSelectorTextSame('.q-skip', 'Zum Inhalt springen');
    }

    public function testTheAdminIsInMacedonianToo(): void
    {
        $this->signIn('editor');
        $this->setSetting('site.locale', 'mk');
        $this->content('post', 'Здраво')->published()->create();
        $this->client->request('GET', '/admin');

        self::assertMatchesRegularExpression('/^(Добро утро|Добар ден|Добра вечер), Editor$/u', $this->client->getCrawler()->filter('main h1')->text());
        self::assertSelectorTextSame('.home-week h2', 'Оваа недела');
        self::assertSelectorTextSame('.q-skip', 'Прескокни до содржината');
    }
}
