<?php

declare(strict_types=1);

namespace Quire\Newsletter\Tests;

use Quire\Newsletter\Internal\Job\SendConfirmation;
use Quire\Newsletter\Internal\Subscribers;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A confirm link's page changes nothing when opened; its button subscribes, once, only from the site's
 * own page and only with the whole link; an expired one can ask for a new one.
 */
final class ConfirmTest extends NewsletterTestCase
{
    public function testOpeningTheLinkChangesNothingAndItsButtonSubscribes(): void
    {
        $link = $this->pending('ada@example.test');

        // Mail scanners open every link
        $page = $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Confirm your subscription');
        self::assertStringContainsString('a•••@example.test', $page->filter('main')->text());
        self::assertStringNotContainsString('ada@example.test', (string) $this->client->getResponse()->getContent(), 'A forwarded link doesn\'t give the address away.');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame('pending', $this->statusOf('ada@example.test'));

        $this->client->submit($page->selectButton('Yes, send me the newsletter')->form(), [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'You\'re subscribed');
        self::assertSame('subscribed', $this->statusOf('ada@example.test'));
        self::assertSame('2026-12-10 10:00:05+00', $this->connection()->fetchOne('SELECT confirmed_at FROM quire.newsletter_subscriber'));

        // Pressed again, or opened again: it says so, and changes nothing
        $this->client->request('POST', $link, [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertSelectorTextContains('h1', 'You\'re subscribed');
        $this->client->request('GET', $link);
        self::assertSelectorTextContains('h1', 'You\'re subscribed');
    }

    public function testTheButtonWorksOnlyFromTheSitesOwnPage(): void
    {
        $link = $this->pending('ada@example.test');

        $this->client->request('POST', $link, [], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $link);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('pending', $this->statusOf('ada@example.test'));
    }

    public function testAWrongSecretConfirmsNothingAndLooksLikeNoLinkAtAll(): void
    {
        $link = $this->pending('ada@example.test');
        [$selector] = explode('.', substr($link, \strlen('/newsletter/confirm/')));
        $wrong = '/newsletter/confirm/'.$selector.'.'.str_repeat('A', 43);

        for ($i = 0; $i < 5; ++$i) {
            $this->client->request('POST', $wrong, [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
            self::assertResponseStatusCodeSame(404);
        }

        $wrongPage = (string) $this->client->getResponse()->getContent();
        $this->client->request('GET', '/newsletter/confirm/'.str_repeat('B', 22).'.'.str_repeat('A', 43));
        self::assertResponseStatusCodeSame(404);
        self::assertSame($wrongPage, (string) $this->client->getResponse()->getContent(), 'A wrong secret and an unknown link: the same page.');
        self::assertSame('pending', $this->statusOf('ada@example.test'));

        $this->client->request('POST', $link, [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertSame('subscribed', $this->statusOf('ada@example.test'), 'The real link still works.');
    }

    public function testAnExpiredLinkConfirmsNothingAndAsksForANewOne(): void
    {
        $link = $this->pending('ada@example.test');
        $this->clock->modify(\sprintf('+%d days', Subscribers::CONFIRM_DAYS));

        $this->client->request('POST', $link, [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseStatusCodeSame(410);
        self::assertSame('pending', $this->statusOf('ada@example.test'));

        $page = $this->client->request('GET', $link);
        self::assertResponseStatusCodeSame(410);
        self::assertSelectorTextContains('h1', 'This link has expired');

        $this->resend('ada@example.test');
        $this->client->submit($page->selectButton('Send a new link to a•••@example.test')->form(), [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[role="status"]', 'We’ve sent a new link to a•••@example.test.');
        $this->jobs();

        $mails = $this->mails();
        self::assertCount(2, $mails);
        $this->client->request('POST', $this->confirmLink($mails[1]), [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertSame('subscribed', $this->statusOf('ada@example.test'));
    }

    public function testOnlyAnExpiredLinkOfAPendingAddressAsksForANewOne(): void
    {
        $link = $this->pending('ada@example.test');

        $this->client->request('POST', $link.'/renew', [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Confirm your subscription', 'It still works: its own page, nothing sent.');
        $this->client->request('POST', $link.'/renew');
        self::assertResponseStatusCodeSame(403);
        $this->jobs();
        self::assertCount(1, $this->mails());
    }

    public function testAMailSentTwiceLeavesBothLinksWorking(): void
    {
        $link = $this->pending('ada@example.test');
        $id = $this->connection()->fetchOne('SELECT id FROM quire.newsletter_subscriber');
        \assert(\is_string($id));

        // A retried job
        $this->service(MessageBusInterface::class)->dispatch(new SendConfirmation($id));
        $this->jobs();
        self::assertCount(2, $this->mails());

        $this->client->request('POST', $link, [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertSame('subscribed', $this->statusOf('ada@example.test'), 'The first link still works.');
    }

    /**
     * Signs the address up and gives the path of the link mailed to it.
     */
    private function pending(string $email): string
    {
        $this->signUp($email);
        $this->jobs();
        $mails = $this->mails();
        self::assertCount(1, $mails);

        return $this->confirmLink($mails[0]);
    }
}
