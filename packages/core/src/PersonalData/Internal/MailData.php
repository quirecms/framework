<?php

declare(strict_types=1);

namespace Quire\PersonalData\Internal;

use Doctrine\DBAL\Connection;
use Quire\Jobs\Internal\QuireTransportFactory;
use Quire\PersonalData\EmailAddress;
use Quire\PersonalData\ErasePage;
use Quire\PersonalData\ExportGroup;
use Quire\PersonalData\ExportPage;
use Quire\PersonalData\PersonalDataEraserInterface;
use Quire\PersonalData\PersonalDataExporterInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Mime\Email;

/**
 * Emails to the address that wait to be sent, or failed. Emails already sent are with the mail
 * provider, not the site.
 *
 * @internal
 */
final readonly class MailData implements PersonalDataExporterInterface, PersonalDataEraserInterface
{
    public const string ID = 'quire.mail';

    private const int PAGE = 100;

    public function __construct(
        private Connection $connection,
        private PersonalDataKey $key,
        #[Autowire(service: 'messenger.default_serializer')]
        private SerializerInterface $serializer,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'Emails not sent yet';
    }

    public function export(EmailAddress $email, int $page): ExportPage
    {
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT body, headers, queue_name, created_at FROM %s WHERE headers LIKE ? ORDER BY id LIMIT ? OFFSET ?', QuireTransportFactory::TABLE),
            ['%'.$this->needle($email).'%', self::PAGE, ($page - 1) * self::PAGE],
        );
        $items = [];

        foreach ($rows as $row) {
            $items[] = [
                'subject' => $this->subject($row),
                'state' => 'failed' === $row['queue_name'] ? 'failed' : 'waiting',
                'created_at' => \is_string($row['created_at']) ? $row['created_at'] : null,
            ];
        }

        return new ExportPage([] === $items ? [] : [new ExportGroup('Emails not sent yet', $items)], \count($rows) < self::PAGE);
    }

    public function erase(EmailAddress $email, int $page): ErasePage
    {
        $removed = $this->connection->executeStatement(\sprintf('DELETE FROM %s WHERE headers LIKE ?', QuireTransportFactory::TABLE), ['%'.$this->needle($email).'%']);

        return new ErasePage(\is_int($removed) ? $removed : (int) $removed);
    }

    private function needle(EmailAddress $email): string
    {
        return bin2hex($this->key->fingerprint($email));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function subject(array $row): ?string
    {
        $decoded = \is_string($row['headers']) ? json_decode($row['headers'], true) : null;
        $headers = array_filter(\is_array($decoded) ? $decoded : [], static fn (mixed $value, mixed $name): bool => \is_string($name) && \is_string($value), \ARRAY_FILTER_USE_BOTH);

        if (!\is_string($row['body'])) {
            return null;
        }

        try {
            /** @var array<string, string> $headers */
            $envelope = $this->serializer->decode(['body' => $row['body'], 'headers' => $headers]);
        } catch (\Throwable) {
            return null;
        }

        $message = $envelope->getMessage();

        return $message instanceof SendEmailMessage && $message->getMessage() instanceof Email ? $message->getMessage()->getSubject() : null;
    }
}
