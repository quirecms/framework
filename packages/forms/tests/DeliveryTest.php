<?php

declare(strict_types=1);

namespace Quire\Forms\Tests;

use Psr\Cache\CacheItemPoolInterface;
use Quire\Content\Content;
use Quire\Forms\Internal\Delivery\Links;
use Quire\Forms\Internal\FormRenderer;
use Quire\Forms\Internal\FormsData;
use Quire\Forms\Internal\RenderToken;
use Quire\Mail\Internal\Transports;
use Quire\Media\FileField;
use Quire\PersonalData\EmailAddress;
use Quire\Runtime\SiteReport;
use Quire\Storage\ObjectStore;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mime\Email;

/**
 * A publication's PDF for an email address: the form is shown only for an item whose file is withheld,
 * bound to it by its token; a link is mailed, which opens a page that changes nothing; its button spends
 * one of five uses and sends the browser to a short-lived URL of the file.
 */
final class DeliveryTest extends ExtensionTestCase
{
    use ClockSensitiveTrait;

    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-media', 'quire-fixture-pages', 'quire-fixture-media', 'quire-forms', 'quire-fixture-forms'];

    private const string SAME_ORIGIN = 'same-origin';

    private MockClock $clock;

    private Content $report;

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->service(CacheItemPoolInterface::class)->clear();
        $clock = self::mockTime(new \DateTimeImmutable('2026-12-09 10:00:00+00:00'));
        \assert($clock instanceof MockClock);
        $this->clock = $clock;
        self::getContainer()->set(Transports::class, new Transports(['smtp://smtp.example.test:587']));
        $this->report = $this->publication('Annual report');
    }

    public function testTheFormIsShownOnlyForAnItemWhoseFileIsWithheld(): void
    {
        $render = fn (string $form, ?string $item): string => $this->service(FormRenderer::class)->render($form, $item);

        $form = new Crawler($render('pdf', $this->report->id));
        self::assertSame($this->report->id, $form->filter('input[name="target"]')->attr('value'));
        self::assertSame(['fields[email]', 'fields[newsletter]'], $form->filter('[name^="fields"]')->each(static fn (Crawler $input): string => (string) $input->attr('name')));

        self::assertSame('', $render('pdf', $this->publication('Open report', gated: false)->id), 'Not withheld: it\'s downloaded directly, the form would be a detour.');
        self::assertSame('', $render('cover', $this->report->id), 'A field nobody withholds is never delivered.');
        self::assertSame('', $render('pdf', $this->publication('Draft', published: false)->id), 'Visitors can\'t see a draft.');
        self::assertSame('', $render('pdf', $this->publication('Public file', disk: FileField::PUBLIC_DISK)->id), 'A public disk\'s file has a lasting URL: asking for an address protects nothing.');
        self::assertSame('', $render('pdf', null), 'A delivering form needs its item.');
        self::assertSame('', $render('contact', $this->report->id), 'A form that delivers nothing takes no item.');
        self::assertSame('', $render('pdf', 'not-an-id'));
    }

    public function testALinkIsMailedAndTheButtonSendsTheFile(): void
    {
        $crawler = $this->send('Ada@EXAMPLE.test');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Ada@EXAMPLE.test', $crawler->filter('.quire-form--sent')->text(), 'The address as typed, to spot a typo.');
        self::assertCount(1, $crawler->filter('.quire-form__again button'), 'It can be sent again.');
        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_link'));
        self::assertSame([], $this->mails(), 'Mailed in the background.');

        $this->runJobs();
        $mails = $this->mails();
        self::assertCount(1, $mails, 'The link only: the site isn\'t mailed every request.');
        $mail = $mails[0];
        \assert($mail instanceof Email);
        self::assertSame('ada@example.test', $mail->getTo()[0]->getAddress());
        self::assertSame('office@example.test', $mail->getReplyTo()[0]->getAddress(), 'Where "reply to be removed" goes.');
        self::assertSame('Your download: Annual report', $mail->getSubject());
        self::assertDoesNotMatchRegularExpression('/<img[^>]+src="https?:/i', (string) $mail->getHtmlBody(), 'No remote images: nothing tracks.');
        $url = $this->linkIn($mail);
        self::assertStringContainsString($url, (string) $mail->getHtmlBody());

        // Opening it changes nothing: mail scanners open every link
        $page = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->uses());
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        self::assertStringNotContainsString('ada@example.test', (string) $this->client->getResponse()->getContent(), 'A forwarded link doesn\'t give the address away.');

        $this->client->submit($page->filter('.quire-download form')->form(), [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertResponseStatusCodeSame(303);
        $file = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringContainsString('_expiration='.$this->clock->now()->modify('+10 minutes')->getTimestamp(), $file, 'A storage URL that works for ten minutes, never in an email.');
        self::assertStringContainsString('download=', $file, 'Saved as the file\'s own name.');
        self::assertSame(1, $this->uses());

        $this->client->request('GET', $file);
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('attachment;', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        self::assertStringContainsString('report.pdf', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
    }

    public function testAWrongSecretSpendsNothingAndLooksLikeNoLink(): void
    {
        $url = $this->link();
        $wrong = substr($url, 0, -4).'AAAA';
        $unknown = '/forms/download/AAAAAAAAAAAAAAAAAAAAAA.'.str_repeat('A', 43);

        for ($i = 0; $i < 5; ++$i) {
            $this->client->request('POST', $wrong, [], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
            self::assertResponseStatusCodeSame(404);
        }

        self::assertSame(0, $this->uses(), 'Knowing the selector alone burns no use.');

        // Nor at the spend itself: the secret is part of what the database matches
        for ($i = 0; $i < 5; ++$i) {
            self::assertNull($this->service(Links::class)->spend(substr($wrong, \strlen('/forms/download/'))));
        }
        self::assertSame(0, $this->uses());

        $this->client->request('GET', $wrong);
        $wrongPage = [$this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent()];
        $this->client->request('GET', $unknown);
        self::assertSame($wrongPage, [$this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent()], 'A wrong secret and an unknown link can\'t be told apart.');

        $this->client->request('POST', $url, [], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertResponseStatusCodeSame(303, 'The real link still works.');
    }

    public function testOnlyTheSitesOwnPagesSpendALink(): void
    {
        $url = $this->link();

        $this->client->request('POST', $url, [], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $url);
        self::assertResponseStatusCodeSame(403, 'Without the browser saying where it came from.');
        self::assertSame(0, $this->uses());
    }

    public function testALinkWorksFiveTimesThenANewOneIsSentAndTheOldOneEnds(): void
    {
        $url = $this->link();

        for ($i = 0; $i < Links::USES; ++$i) {
            $this->client->request('POST', $url, [], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
            self::assertResponseStatusCodeSame(303);
        }

        $page = $this->client->request('POST', $url, [], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertResponseStatusCodeSame(410);
        self::assertSame(Links::USES, $this->uses(), 'Never a sixth.');
        self::assertStringContainsString('a•••@example.test', $page->filter('.quire-download form button')->text());

        $this->clock->modify('+2 minutes');
        $this->client->submit($page->filter('.quire-download form')->form(), [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[role="status"]', 'a•••@example.test');
        $this->runJobs();
        $mails = self::getMailerMessages();
        $renewed = end($mails);
        \assert($renewed instanceof Email);
        $new = $this->linkIn($renewed);
        self::assertNotSame($url, $new);

        $this->client->request('POST', $new, [], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertResponseStatusCodeSame(303);
        $this->client->request('GET', $new);
        self::assertResponseIsSuccessful();

        // An unused earlier link ends when a new one is sent for the same file
        $this->clock->modify('+2 minutes');
        $this->client->request('POST', $url.'/renew', [], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        $this->client->request('GET', $new);
        self::assertResponseStatusCodeSame(410, 'Renewed again from the old link: the one before ends.');
    }

    public function testALinkExpiresAfterAWeek(): void
    {
        $url = $this->link();
        $this->clock->modify('+7 days +1 second');

        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(410);
        self::assertSelectorTextContains('h1', 'This link has expired');
        $this->client->request('POST', $url, [], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertResponseStatusCodeSame(410);
        self::assertSame(0, $this->uses());
    }

    public function testALinkStopsWhenItsFileIsNoLongerWithheldOrPublished(): void
    {
        $url = $this->link();

        $this->connection()->executeStatement('UPDATE quire.content SET fields = jsonb_set(fields, \'{gated}\', \'false\') WHERE id = ?', [$this->report->id]);
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(410);
        self::assertSelectorTextContains('h1', 'This file is no longer available');

        $this->connection()->executeStatement('UPDATE quire.content SET fields = jsonb_set(fields, \'{gated}\', \'true\'), status = \'draft\' WHERE id = ?', [$this->report->id]);
        $this->client->request('POST', $url, [], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertResponseStatusCodeSame(410);
        self::assertSame(0, $this->uses(), 'Nothing spent on a file it can\'t send.');
    }

    /**
     * A members-only item's file goes to no address, even when a member asks: the address isn't theirs
     * to prove, so the file would reach whoever typed it.
     */
    public function testAMembersOnlyItemsFileIsNeverDelivered(): void
    {
        $object = $this->service(ObjectStore::class)->store(FileField::PRIVATE_DISK, "%PDF-1.4\n%%EOF\n");
        $notice = $this->content('notice', 'Members meeting')
            ->fields(['audience' => 'members', 'leaflet' => ['id' => $object->id, 'name' => 'agenda.pdf', 'type' => 'application/pdf', 'size' => $object->size], 'leaflet_gated' => true])
            ->published(new \DateTimeImmutable('2020-01-01'))
            ->create();

        $this->signIn('member');
        self::assertSame('', $this->service(FormRenderer::class)->render('leaflet', $notice->id), 'Not shown, though the member sees the page.');

        $token = $this->service(RenderToken::class)->issue('leaflet', $notice->id);
        $this->clock->modify('+5 seconds');
        $this->client->request('POST', '/forms/leaflet', ['token' => $token, 'back' => '/', 'website' => '', 'target' => $notice->id, 'fields' => ['email' => 'someone@example.test']], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertResponseStatusCodeSame(410, 'A forged token still gets nothing.');
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_link'));
    }

    public function testThoseWhoMayEditTheItemAreToldWhyTheFormIsntShown(): void
    {
        $open = $this->publication('Open report', gated: false);

        self::assertSame('', $this->service(FormRenderer::class)->render('pdf', $open->id), 'Visitors see nothing.');

        $this->signIn();
        $note = $this->service(FormRenderer::class)->render('pdf', $open->id);
        self::assertStringContainsString('Visitors don’t see the form “Get the PDF” here.', $note);
        self::assertStringNotContainsString('<form', $note);
    }

    /**
     * The mail tells its recipient to reply to have their address removed: a form whose replies would go
     * nowhere isn't shown, can't be sent, and the site report says why.
     */
    public function testAFormWhoseRepliesWouldGoNowhereDeliversNothing(): void
    {
        self::assertSame('', $this->service(FormRenderer::class)->render('pdf_noreply', $this->report->id));

        $token = $this->service(RenderToken::class)->issue('pdf_noreply', $this->report->id);
        $this->clock->modify('+5 seconds');
        $this->client->request('POST', '/forms/pdf_noreply', ['token' => $token, 'back' => '/', 'website' => '', 'target' => $this->report->id, 'fields' => ['email' => 'ada@example.test']], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
        self::assertResponseStatusCodeSame(410);
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_link'));

        $warnings = $this->service(SiteReport::class)->report()['warnings'];
        self::assertCount(1, array_filter($warnings, static fn (string $warning): bool => str_contains($warning, 'The form "pdf_noreply" delivers a file, but isn\'t shown')));

        $this->signIn();
        self::assertStringContainsString('replies have nowhere to go', $this->service(FormRenderer::class)->render('pdf_noreply', $this->report->id));
    }

    public function testALinkIsntMailedOnceRepliesHaveNowhereToGo(): void
    {
        $this->send('ada@example.test');
        // The form's version names no address any more, and the setting none: as if both were removed meanwhile
        $this->connection()->executeStatement('UPDATE quire.forms_version SET definition = definition - \'notify\'');

        $this->runJobs();

        self::assertSame([], $this->mails());
    }

    public function testTheTokenBindsTheFormToItsItem(): void
    {
        $other = $this->publication('Other report');
        $token = $this->token($this->report);
        $this->clock->modify('+5 seconds');

        $this->client->request('POST', '/forms/pdf', ['token' => $token, 'back' => '/', 'website' => '', 'target' => $other->id, 'fields' => ['email' => 'ada@example.test']], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);

        self::assertResponseStatusCodeSame(422);
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_submission'));
    }

    public function testAnAddressGetsAFewLinksADayAndNoneWithinAMinute(): void
    {
        $this->send('ada@example.test');
        $this->send('ada@example.test');
        self::assertSelectorTextContains('.quire-form--sent [role="status"]', 'less than a minute ago');
        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_link'), 'Pressed twice, sent once.');

        $this->clock->modify('+61 seconds');
        $this->send('ADA@example.test');
        $this->clock->modify('+61 seconds');
        $this->send('ada@EXAMPLE.test');
        self::assertEquals(3, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_link'));

        $this->clock->modify('+61 seconds');
        $this->send('ada@example.test', item: $this->publication('Another'));
        self::assertResponseStatusCodeSame(429, 'Across items and however it\'s written.');
        self::assertEquals(3, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_link'));

        $this->clock->modify('+1 day');
        $this->service(CacheItemPoolInterface::class)->clear(); // the per-IP limit's window, which reads the real time
        $this->send('ada@example.test');
        self::assertResponseIsSuccessful();
    }

    public function testAScriptANewAndAKnownAddressGetTheSameAnswer(): void
    {
        $page = fn (): string => (string) preg_replace('/name="token" value="[^"]*"/', '', (string) $this->client->getResponse()->getContent());

        $this->send('ada@example.test');
        $this->clock->modify('+61 seconds');
        $this->send('ada@example.test');
        $known = $page();
        $this->send('bob@example.test');
        $new = $page();
        $this->send('cy@example.test', extra: ['website' => 'https://spam.example']);
        $script = $page();

        self::assertSame(str_replace('ada@', 'bob@', $known), $new);
        self::assertSame(str_replace('bob@', 'cy@', $new), $script);
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_submission WHERE subject_email = \'cy@example.test\''), 'The script\'s is neither kept nor sent.');
    }

    public function testTheLinksAreShownExportedAndErasedWithTheirSubmission(): void
    {
        $this->link();
        $id = $this->connection()->fetchOne('SELECT id FROM quire.forms_submission');
        self::assertIsString($id);

        $this->signIn();
        $this->client->request('GET', '/admin/forms/pdf/'.$id);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'used 0 of 5 times');
        self::assertSelectorTextContains('main', 'Asked for: To send you the link.');

        $data = $this->service(FormsData::class);
        $export = json_encode($data->export(EmailAddress::parse('ada@example.test'), 1)->groups, \JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Download link 1', $export);

        $data->erase(EmailAddress::parse('ada@example.test'), 1);
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.forms_link'));
    }

    private function publication(string $title, bool $gated = true, bool $published = true, string $disk = FileField::PRIVATE_DISK): Content
    {
        $object = $this->service(ObjectStore::class)->store($disk, "%PDF-1.4\n%%EOF\n");
        $item = $this->content('publication', $title)
            ->fields(['pdf' => ['id' => $object->id, 'name' => 'report.pdf', 'type' => 'application/pdf', 'size' => $object->size], 'gated' => $gated]);

        return $published ? $item->published(new \DateTimeImmutable('2020-01-01'))->create() : $item->create();
    }

    private function token(Content $item): string
    {
        return (string) new Crawler($this->service(FormRenderer::class)->render('pdf', $item->id))->filter('input[name="token"]')->attr('value');
    }

    /**
     * @param array<string, string> $extra
     */
    private function send(string $email, ?Content $item = null, array $extra = []): Crawler
    {
        $item ??= $this->report;
        $token = $this->token($item);
        $this->clock->modify('+5 seconds');

        return $this->client->request('POST', '/forms/pdf', ['token' => $token, 'back' => '/', 'website' => '', 'target' => $item->id, ...$extra, 'fields' => ['email' => $email]], [], ['HTTP_SEC_FETCH_SITE' => self::SAME_ORIGIN]);
    }

    /**
     * A link mailed to ada@example.test, as a path.
     */
    private function link(): string
    {
        $this->send('ada@example.test');
        $this->runJobs();
        $mail = self::getMailerMessages()[0] ?? null;
        \assert($mail instanceof Email);

        return $this->linkIn($mail);
    }

    private function linkIn(Email $mail): string
    {
        self::assertSame(1, preg_match('~https?://[^/\s]+(/forms/download/[A-Za-z0-9_-]{22}\.[A-Za-z0-9_-]{43})~', (string) $mail->getTextBody(), $match), 'An absolute link, from the configured address.');

        return $match[1];
    }

    private function uses(): int
    {
        $uses = $this->connection()->fetchOne('SELECT max(uses) FROM quire.forms_link');

        return is_numeric($uses) ? (int) $uses : 0;
    }

    /**
     * Read anew each time: the assertions don't narrow what's sent later.
     *
     * @phpstan-impure
     *
     * @return list<\Symfony\Component\Mime\RawMessage>
     */
    private function mails(): array
    {
        return array_values(self::getMailerMessages());
    }
}
