<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal;

use Doctrine\DBAL\Connection;
use Quire\PersonalData\EmailAddress;
use Quire\PersonalData\ErasePage;
use Quire\PersonalData\ExportGroup;
use Quire\PersonalData\ExportPage;
use Quire\PersonalData\PersonalDataEraserInterface;
use Quire\PersonalData\PersonalDataExporterInterface;

/**
 * A person's newsletter subscription, in their data requests: exported, and erased with its links and
 * the counts kept for its address.
 *
 * @internal
 */
final readonly class NewsletterData implements PersonalDataExporterInterface, PersonalDataEraserInterface
{
    public const string ID = 'quire-newsletter.subscribers';

    public function __construct(
        private Subscribers $subscribers,
        private AddressLimits $limits,
        private Connection $connection,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'Newsletter subscription';
    }

    public function export(EmailAddress $email, int $page): ExportPage
    {
        $subscriber = $this->subscribers->byEmail($email->value);

        if (null === $subscriber) {
            return new ExportPage([]);
        }

        $issues = $this->connection->fetchAllAssociative('SELECT i.subject, d.sent_at FROM quire.newsletter_delivery d JOIN quire.newsletter_issue i ON i.id = d.issue_id WHERE d.subscriber_id = ? AND d.sent_at IS NOT NULL ORDER BY d.sent_at', [$subscriber['id']]);
        $sent = array_map(static fn (array $row): array => ['Issue' => \is_string($row['subject']) ? $row['subject'] : '', 'Sent' => \is_string($row['sent_at']) ? $row['sent_at'] : ''], $issues);

        return new ExportPage([...[new ExportGroup('Newsletter subscription', [[
            'Email' => $subscriber['email'],
            'Status' => $subscriber['status'],
            'Signed up' => $subscriber['created_at'],
            'Where' => $subscriber['source'],
            'What was agreed to' => $subscriber['wording'],
            'Last confirm link' => $subscriber['last_link_at'] ?? '',
            'Confirmed' => $subscriber['confirmed_at'] ?? '',
            'Unsubscribed' => $subscriber['unsubscribed_at'] ?? '',
        ]])], ...[] === $sent ? [] : [new ExportGroup('Newsletter issues sent', $sent)]]);
    }

    public function erase(EmailAddress $email, int $page): ErasePage
    {
        // Its confirm links, deliveries and unsubscribe links go with it (cascade)
        $removed = (int) $this->connection->executeStatement('DELETE FROM quire.newsletter_subscriber WHERE email = ?', [$email->value]);
        $this->limits->forget($email->value);

        return new ErasePage($removed);
    }
}
