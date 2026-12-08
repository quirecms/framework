<?php

declare(strict_types=1);

namespace Quire\Newsletter\Tests;

use Quire\Forms\SubmissionGuard;
use Quire\Newsletter\Internal\AddressLimits;
use Quire\Newsletter\Internal\SignupForm;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A signup makes a pending address and mails it a link to confirm. Every address gets the same answer,
 * on the list or not, and a script's signup is answered alike and keeps nothing; the form is protected
 * as quire/forms' forms are.
 */
final class SignupTest extends NewsletterTestCase
{
    public function testASignupMakesAPendingAddressAndMailsItALinkToConfirm(): void
    {
        $this->signUp('Ada@Example.TEST');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame(['pending', 'footer', SignupForm::WORDING], array_values((array) $this->connection()->fetchAssociative('SELECT status, source, wording FROM quire.newsletter_subscriber WHERE email = ?', ['ada@example.test'])));
        self::assertSame([], $this->mails(), 'Mailed in the background.');

        $this->jobs();

        $mails = $this->mails();
        self::assertCount(1, $mails);
        self::assertSame('ada@example.test', $mails[0]->getTo()[0]->getAddress());
        self::assertSame('Confirm your subscription to the newsletter', $mails[0]->getSubject());
        self::assertFalse($mails[0]->getHeaders()->has('List-Unsubscribe'), 'A reply to what the visitor did, not a newsletter.');
        self::assertStringContainsString('/newsletter/confirm/', (string) $mails[0]->getHtmlBody());
        self::assertDoesNotMatchRegularExpression('/<img[^>]+src="https?:/i', (string) $mails[0]->getHtmlBody());
        self::assertSame('pending', $this->statusOf('ada@example.test'), 'Nobody is subscribed by signing up.');
    }

    public function testEveryAddressGetsTheSameAnswerAndOnlyAPendingOneAMail(): void
    {
        $this->connection()->insert('quire.newsletter_subscriber', ['email' => 'sub@example.test', 'status' => 'subscribed', 'source' => 'footer', 'wording' => 'x', 'created_at' => '2026-12-01 10:00:00+00', 'confirmed_at' => '2026-12-01 10:05:00+00']);
        $answers = [];

        foreach (['new@example.test', 'sub@example.test'] as $email) {
            $this->signUp($email);
            self::assertResponseIsSuccessful();
            $answers[$email] = $this->answer($email);
        }

        $this->signUp('bot@example.test', ['website' => 'https://spam.example']);
        self::assertResponseIsSuccessful();
        $answers['bot@example.test'] = $this->answer('bot@example.test');

        self::assertCount(1, array_unique($answers), 'New, subscribed and a script: the same page.');
        self::assertNull($this->statusOf('bot@example.test'), 'A script\'s signup keeps nothing.');
        self::assertSame('subscribed', $this->statusOf('sub@example.test'));

        $this->jobs();
        self::assertSame(['new@example.test'], array_map(static fn (\Symfony\Component\Mime\Email $mail): string => $mail->getTo()[0]->getAddress(), $this->mails()), 'No mail to an address on the list: the form can\'t mail anyone else.');
    }

    public function testAPendingAddressSignedUpAgainGetsANewLinkAndTheOldOneStillWorks(): void
    {
        $this->signUp('ada@example.test');
        $this->jobs();
        $this->clock->modify('+2 minutes');
        $this->resend('ada@example.test');
        $this->signUp('ada@example.test');
        $this->jobs();

        $mails = $this->mails();
        self::assertCount(2, $mails);
        $first = $this->confirmLink($mails[0]);
        self::assertNotSame($first, $this->confirmLink($mails[1]));

        $this->client->request('POST', $first, [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseIsSuccessful();
        self::assertSame('subscribed', $this->statusOf('ada@example.test'));
    }

    public function testAnAddressIsSignedUpAFewTimesADayAndNotTwiceInAMinute(): void
    {
        $this->signUp('ada@example.test');
        $this->signUp('ADA@example.test');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[role="status"]', 'Under a minute: said so, not sent.');

        for ($i = 1; $i < AddressLimits::PER_DAY; ++$i) {
            $this->resend('ada@example.test');
            $this->signUp('Ada@Example.test');
            self::assertResponseIsSuccessful();
        }

        $this->resend('ada@example.test');
        $this->signUp('ada@example.test');
        self::assertResponseStatusCodeSame(429);
        self::assertSelectorTextContains('h1', 'We can\'t send more emails to this address today');

        $this->jobs();
        self::assertCount(AddressLimits::PER_DAY, $this->mails());

        // Counted for an address on the list too, so how often it was sent is all the answer tells
        $this->connection()->insert('quire.newsletter_subscriber', ['email' => 'sub@example.test', 'status' => 'subscribed', 'source' => 'footer', 'wording' => 'x', 'created_at' => '2026-12-01 10:00:00+00']);
        $this->signUp('sub@example.test');
        $this->signUp('sub@example.test');
        self::assertSelectorExists('[role="status"]');
    }

    public function testASignupIsTakenOnlyFromTheSitesOwnPage(): void
    {
        $this->signUp('ada@example.test', server: ['HTTP_SEC_FETCH_SITE' => 'cross-site', 'REMOTE_ADDR' => $this->address()]);
        self::assertResponseStatusCodeSame(403);

        $this->signUp('ada@example.test', server: ['HTTP_ORIGIN' => 'https://evil.example', 'REMOTE_ADDR' => $this->address()]);
        self::assertResponseStatusCodeSame(403);

        $this->signUp('ada@example.test', server: ['REMOTE_ADDR' => $this->address()]);
        self::assertResponseStatusCodeSame(403);

        self::assertNull($this->statusOf('ada@example.test'));
    }

    public function testATokenWorksOnceForItsOwnFormAndPlaceAfterAPersonCouldHaveTypedIt(): void
    {
        $token = (string) new Crawler($this->service(SignupForm::class)->render('footer'))->filter('input[name="token"]')->attr('value');
        $post = fn (array $fields): Crawler => $this->client->request('POST', '/newsletter', [...['token' => $token, 'source' => 'footer', 'email' => 'ada@example.test', 'website' => ''], ...$fields], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'REMOTE_ADDR' => $this->address()]);

        $post([]);
        self::assertResponseStatusCodeSame(422, 'Too soon after it was shown: a script.');

        $this->clock->modify('+5 seconds');
        $post(['source' => 'newsletter-page']);
        self::assertResponseStatusCodeSame(422, 'The place it was shown is signed.');

        $contact = $this->service(SubmissionGuard::class)->token('contact');
        $post(['token' => $contact]);
        self::assertResponseStatusCodeSame(422, 'Another form\'s token.');

        $post([]);
        self::assertResponseIsSuccessful();
        $post([]);
        self::assertResponseStatusCodeSame(422, 'Once.');
        self::assertEquals(1, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_subscriber'));

        $this->clock->modify('+2 days');
        $this->signUp('bob@example.test', ['token' => (string) new Crawler($this->service(SignupForm::class)->render('footer'))->filter('input[name="token"]')->attr('value')]);
        self::assertResponseIsSuccessful();
    }

    public function testAnExpiredTokenShowsTheFormAgainWithWhatWasTyped(): void
    {
        $this->signUp('ada@example.test', ['token' => 'nope']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[role="alert"]');
        self::assertInputValueSame('email', 'ada@example.test');
        self::assertNull($this->statusOf('ada@example.test'));
    }

    public function testNotAnAddressIsSaidSoAtTheField(): void
    {
        $this->signUp('not an address');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#newsletter-footer-email[aria-invalid="true"]');
        self::assertSelectorTextContains('#newsletter-footer-error', 'Enter an email address');
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_subscriber'));
    }

    public function testOneAddressOnTheNetworkSignsUpSoManyTimes(): void
    {
        for ($i = 0; $i < SubmissionGuard::LIMIT; ++$i) {
            $this->signUp(\sprintf('p%d@example.test', $i), server: ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'REMOTE_ADDR' => '203.0.113.7']);
            self::assertResponseIsSuccessful();
        }

        $this->signUp('more@example.test', server: ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'REMOTE_ADDR' => '203.0.113.7']);
        self::assertResponseStatusCodeSame(429);
        self::assertNull($this->statusOf('more@example.test'));

        $this->signUp('other@example.test', server: ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'REMOTE_ADDR' => '198.51.100.9']);
        self::assertResponseIsSuccessful();
    }

    public function testTheNewsletterPageShowsTheForm(): void
    {
        $this->client->request('GET', '/newsletter');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        self::assertSelectorTextContains('h1', 'Get the newsletter');
        self::assertSelectorExists('form#newsletter-newsletter-page input[type="email"][name="email"][required]');
        self::assertSelectorExists('input[name="source"][value="newsletter-page"]');
        self::assertSelectorTextContains('#newsletter-newsletter-page-help', 'We ask you to confirm in an email first');
    }

    public function testAThemeGivesAPlaceItsName(): void
    {
        $this->expectExceptionMessageIsOrContains('A newsletter signup\'s source is lowercase letters');
        $this->service(SignupForm::class)->render('Footer"><script>');
    }
}
