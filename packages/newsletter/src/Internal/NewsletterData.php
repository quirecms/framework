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

        return new ExportPage([new ExportGroup('Newsletter subscription', [[
            'Email' => $subscriber['email'],
            'Status' => $subscriber['status'],
            'Signed up' => $subscriber['created_at'],
            'Where' => $subscriber['source'],
            'What was agreed to' => $subscriber['wording'],
            'Last confirm link' => $subscriber['last_link_at'] ?? '',
            'Confirmed' => $subscriber['confirmed_at'] ?? '',
            'Unsubscribed' => $subscriber['unsubscribed_at'] ?? '',
        ]])]);
    }

    public function erase(EmailAddress $email, int $page): ErasePage
    {
        // Its confirm links go with it (cascade)
        $removed = (int) $this->connection->executeStatement('DELETE FROM quire.newsletter_subscriber WHERE email = ?', [$email->value]);
        $this->limits->forget($email->value);

        return new ErasePage($removed);
    }
}
