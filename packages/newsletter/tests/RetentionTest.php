<?php

declare(strict_types=1);

namespace Quire\Newsletter\Tests;

use Quire\Newsletter\Internal\NewsletterData;
use Quire\Newsletter\Job\PruneSubscribers;
use Quire\PersonalData\EmailAddress;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Addresses never confirmed and unsubscribed ones are deleted after 30 days; subscribed ones stay while
 * they're subscribed. A person's subscription is exported and erased on request, by address in any case.
 */
final class RetentionTest extends NewsletterTestCase
{
    public function testPendingAndUnsubscribedAddressesAreDeletedAfterThirtyDays(): void
    {
        $insert = fn (string $email, string $status, string $created, ?string $link = null, ?string $unsubscribed = null): int|string => $this->connection()->insert('quire.newsletter_subscriber', ['email' => $email, 'status' => $status, 'source' => 'footer', 'wording' => 'x', 'created_at' => $created, 'last_link_at' => $link, 'unsubscribed_at' => $unsubscribed]);
        $insert('old-pending@example.test', 'pending', '2026-10-01 10:00:00+00', '2026-11-09 09:00:00+00');
        $insert('recent-link@example.test', 'pending', '2026-10-01 10:00:00+00', '2026-11-11 09:00:00+00');
        $insert('subscribed@example.test', 'subscribed', '2025-01-01 10:00:00+00', '2025-01-01 10:00:00+00');
        $insert('old-unsub@example.test', 'unsubscribed', '2025-01-01 10:00:00+00', null, '2026-11-09 09:00:00+00');
        $insert('recent-unsub@example.test', 'unsubscribed', '2025-01-01 10:00:00+00', null, '2026-11-20 09:00:00+00');

        $this->service(MessageBusInterface::class)->dispatch(new PruneSubscribers());
        $this->runJobs();

        self::assertSame(['recent-link@example.test', 'recent-unsub@example.test', 'subscribed@example.test'], $this->connection()->fetchFirstColumn('SELECT email FROM quire.newsletter_subscriber ORDER BY email'));
    }

    public function testExpiredLinksAreDeletedButASubscribersRowStays(): void
    {
        $this->signUp('ada@example.test');
        $this->jobs();
        $this->client->request('POST', $this->confirmLink($this->mails()[0]), [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $this->clock->modify('+60 days');

        $this->service(MessageBusInterface::class)->dispatch(new PruneSubscribers());
        $this->runJobs();

        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_confirmation'));
        self::assertSame('subscribed', $this->statusOf('ada@example.test'));
    }

    public function testASubscriptionIsExportedAndErasedByAddressInAnyCase(): void
    {
        $this->signUp('ada@example.test');
        $this->jobs();
        $data = $this->service(NewsletterData::class);

        $export = $data->export(EmailAddress::parse('ADA@Example.test'), 1);
        self::assertCount(1, $export->groups);
        self::assertSame('ada@example.test', $export->groups[0]->items[0]['Email']);
        self::assertSame('pending', $export->groups[0]->items[0]['Status']);
        self::assertSame([], $data->export(EmailAddress::parse('bob@example.test'), 1)->groups);

        self::assertSame(1, $data->erase(EmailAddress::parse('Ada@EXAMPLE.test'), 1)->removed);
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_subscriber'));
        self::assertEquals(0, $this->connection()->fetchOne('SELECT count(*) FROM quire.newsletter_confirmation'), 'Its links go with it.');

        // Its counts too: signed up again at once, it isn't "less than a minute ago"
        $this->signUp('ada@example.test');
        self::assertSelectorNotExists('[role="status"]');
    }
}
