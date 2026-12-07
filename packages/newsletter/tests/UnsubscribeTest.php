<?php

declare(strict_types=1);

namespace Quire\Newsletter\Tests;

use Quire\Newsletter\Internal\Issues;

/**
 * An issue's unsubscribe link: its page changes nothing, its button unsubscribes from the site's own page,
 * and a mail client's one-click (RFC 8058) works from anywhere. Each is idempotent; the same link can
 * subscribe again. A link that isn't one gets the same answers and changes nothing.
 */
final class UnsubscribeTest extends NewsletterTestCase
{
    private string $link;

    #[\Override]
    protected function bulkTransport(): string
    {
        return 'smtp://bulk.example.test:587';
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->subscribed('ada@example.test');
        $issues = $this->service(Issues::class);
        $issues->send($issues->create('News', 'Text.', null));
        $this->jobs();
        $this->link = $this->unsubscribeLink($this->mails()[0]);
    }

    public function testOpeningTheLinkChangesNothingAndItsButtonUnsubscribes(): void
    {
        $page = $this->client->request('GET', $this->link);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame('subscribed', $this->statusOf('ada@example.test'));

        $this->client->submit($page->selectButton('Unsubscribe')->form(), [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'You\'re unsubscribed');
        self::assertSame('unsubscribed', $this->statusOf('ada@example.test'));
        self::assertSame('2026-12-10 10:00:00+00', $this->connection()->fetchOne('SELECT unsubscribed_at FROM quire.newsletter_subscriber'));

        // Again: the same, and the date of the first stays
        $this->clock->modify('+1 hour');
        $this->client->request('POST', $this->link, [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertSelectorTextContains('h1', 'You\'re unsubscribed');
        self::assertSame('2026-12-10 10:00:00+00', $this->connection()->fetchOne('SELECT unsubscribed_at FROM quire.newsletter_subscriber'));
    }

    public function testAMailClientsOneClickWorksFromAnywhere(): void
    {
        $this->client->request('POST', $this->link, ['List-Unsubscribe' => 'One-Click'], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);

        self::assertResponseIsSuccessful();
        self::assertSame('', (string) $this->client->getResponse()->getContent());
        self::assertSame('unsubscribed', $this->statusOf('ada@example.test'));
    }

    public function testThePagesButtonIsntTakenFromElsewhere(): void
    {
        $this->client->request('POST', $this->link, [], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $this->link, ['List-Unsubscribe' => 'one-click'], [], ['HTTP_ORIGIN' => 'https://evil.example']);
        self::assertResponseStatusCodeSame(403, 'Only the exact one-click body skips the check.');
        self::assertSame('subscribed', $this->statusOf('ada@example.test'));
    }

    public function testALinkThatIsntOneChangesNothingAndAnswersAlike(): void
    {
        [$selector] = explode('.', substr($this->link, \strlen('/newsletter/unsubscribe/')));
        $forged = '/newsletter/unsubscribe/'.$selector.'.'.str_repeat('A', 43);
        $unknown = '/newsletter/unsubscribe/'.str_repeat('B', 22).'.'.str_repeat('A', 43);

        $this->client->request('POST', $forged, ['List-Unsubscribe' => 'One-Click'], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        self::assertResponseIsSuccessful();
        self::assertSame('', (string) $this->client->getResponse()->getContent(), 'The same as a real one.');

        $this->client->request('GET', $forged);
        self::assertResponseStatusCodeSame(404);
        $forgedPage = (string) $this->client->getResponse()->getContent();
        $this->client->request('GET', $unknown);
        self::assertSame($forgedPage, (string) $this->client->getResponse()->getContent());
        self::assertSelectorTextContains('h1', 'This address isn\'t on the list');

        $this->client->request('POST', $forged, [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('subscribed', $this->statusOf('ada@example.test'));
    }

    public function testTheSameLinkSubscribesAgain(): void
    {
        $this->client->request('POST', $this->link, ['List-Unsubscribe' => 'One-Click']);
        $page = $this->client->request('GET', $this->link);
        self::assertSelectorTextContains('h1', 'You\'re unsubscribed');

        $this->client->request('POST', $this->link.'/again', [], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
        self::assertResponseStatusCodeSame(403);

        $this->client->submit($page->selectButton('Subscribe again')->form(), [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertSelectorTextContains('h1', 'You\'re subscribed again');
        self::assertSame(['subscribed', 'resubscribe', null], array_values((array) $this->connection()->fetchAssociative('SELECT status, source, unsubscribed_at FROM quire.newsletter_subscriber')));
    }

    public function testAnOldConfirmLinkDoesntSubscribeAnAddressThatLeft(): void
    {
        // Ada signs up again but doesn't confirm, then a confirm link of hers is pressed after she left
        $this->connection()->update('quire.newsletter_subscriber', ['status' => 'pending'], ['email' => 'ada@example.test']);
        $id = $this->connection()->fetchOne('SELECT id FROM quire.newsletter_subscriber');
        \assert(\is_string($id));
        $confirm = $this->service(\Quire\Newsletter\Internal\Subscribers::class)->link($id);
        \assert(\is_string($confirm));
        $this->connection()->update('quire.newsletter_subscriber', ['status' => 'unsubscribed', 'unsubscribed_at' => '2026-12-10 10:00:00+00'], ['id' => $id]);

        $this->client->request('POST', '/newsletter/confirm/'.$confirm, [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        self::assertSame('unsubscribed', $this->statusOf('ada@example.test'), 'Subscribing again has its own way.');
    }

    public function testTypingAnAddressThatLeftKeepsItsOptOutUntilItsConfirmed(): void
    {
        $this->client->request('POST', $this->link, ['List-Unsubscribe' => 'One-Click']);
        $left = $this->connection()->fetchOne('SELECT unsubscribed_at FROM quire.newsletter_subscriber');
        self::assertIsString($left);

        $this->clock->modify('+1 day');
        $this->signUp('ada@example.test');
        $this->jobs();
        self::assertSame(['pending', $left], array_values((array) $this->connection()->fetchAssociative('SELECT status, unsubscribed_at FROM quire.newsletter_subscriber')), 'Its owner\'s opt-out stays on record.');

        $this->client->request('POST', $this->confirmLink($this->mails()[1]), [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertSame(['subscribed', null], array_values((array) $this->connection()->fetchAssociative('SELECT status, unsubscribed_at FROM quire.newsletter_subscriber')));
    }
}
