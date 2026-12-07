<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Quire\Clock\Instant;
use Quire\Mail\Mailer;
use Quire\Mail\MailNotConfiguredException;
use Quire\Newsletter\Internal\Job\SendIssue;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The newsletter's issues: drafts an editor writes, each sent once, to the addresses subscribed when it's
 * sent.
 *
 * @internal
 */
final readonly class Issues
{
    private const string COLUMNS = 'id, subject, body, status, created_by, created_at, updated_at, sending_at, sent_at, recipients';

    public const int MAX_SUBJECT = 200;

    public const int MAX_BODY = 100_000;

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private Mailer $mailer,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @return string Its ID
     */
    public function create(string $subject, string $body, ?string $createdBy): string
    {
        $this->check($subject, $body);
        $now = $this->clock->now()->format(Instant::SQL);
        $id = $this->connection->fetchOne("INSERT INTO quire.newsletter_issue (subject, body, status, created_by, created_at, updated_at) VALUES (?, ?, 'draft', ?, ?, ?) RETURNING id", [$subject, $body, $createdBy, $now, $now]);
        \assert(\is_string($id));

        return $id;
    }

    /**
     * @throws \LogicException when it was sent already
     */
    public function update(string $id, string $subject, string $body): void
    {
        $this->check($subject, $body);

        if (1 !== $this->connection->executeStatement("UPDATE quire.newsletter_issue SET subject = ?, body = ?, updated_at = ? WHERE id = ? AND status = 'draft'", [$subject, $body, $this->clock->now()->format(Instant::SQL), $id])) {
            throw new \LogicException('Only a draft can be changed: this issue was sent.');
        }
    }

    /**
     * @return array{id: string, subject: string, body: string, status: string, created_by: ?string, created_at: string, updated_at: string, sending_at: ?string, sent_at: ?string, recipients: ?int}|null
     */
    public function get(string $id): ?array
    {
        if (1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $id)) {
            return null;
        }

        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM quire.newsletter_issue WHERE id = ?', [$id]);

        return false === $row ? null : $this->issue($row);
    }

    /**
     * @return list<array{id: string, subject: string, body: string, status: string, created_by: ?string, created_at: string, updated_at: string, sending_at: ?string, sent_at: ?string, recipients: ?int}>
     */
    public function all(): array
    {
        return array_map($this->issue(...), $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM quire.newsletter_issue ORDER BY created_at DESC, id DESC'));
    }

    /**
     * How many addresses an issue sent now would go to.
     */
    public function audience(): int
    {
        $count = $this->connection->fetchOne("SELECT count(*) FROM quire.newsletter_subscriber WHERE status = 'subscribed'");

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Sends a draft to every address subscribed now, once: in the background, a batch a minute.
     *
     * @return int How many it goes to
     *
     * @throws MailNotConfiguredException when the site sends no bulk email
     * @throws \LogicException            when it was sent already
     */
    public function send(string $id): int
    {
        if (!$this->mailer->sendsBulk()) {
            throw new MailNotConfiguredException(bulk: true);
        }

        $recipients = $this->connection->transactional(function () use ($id): int {
            $now = $this->clock->now()->format(Instant::SQL);

            // Sent once: only a draft starts sending, and only one request can make it so
            if (1 !== $this->connection->executeStatement("UPDATE quire.newsletter_issue SET status = 'sending', sending_at = ? WHERE id = ? AND status = 'draft'", [$now, $id])) {
                throw new \LogicException('This issue was sent already.');
            }

            $recipients = (int) $this->connection->executeStatement("INSERT INTO quire.newsletter_delivery (issue_id, subscriber_id) SELECT ?, id FROM quire.newsletter_subscriber WHERE status = 'subscribed'", [$id]);
            $this->connection->executeStatement('UPDATE quire.newsletter_issue SET recipients = ? WHERE id = ?', [$recipients, $id]);

            return $recipients;
        });

        $this->bus->dispatch(new SendIssue($id));

        return $recipients;
    }

    private function check(string $subject, string $body): void
    {
        if ('' === trim($subject) || mb_strlen($subject) > self::MAX_SUBJECT || 1 === preg_match('/[\r\n]/', $subject)) {
            throw new \InvalidArgumentException(\sprintf('An issue\'s subject is one line of up to %d characters.', self::MAX_SUBJECT));
        }

        if ('' === trim($body) || mb_strlen($body) > self::MAX_BODY) {
            throw new \InvalidArgumentException(\sprintf('An issue\'s text is up to %d characters.', self::MAX_BODY));
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{id: string, subject: string, body: string, status: string, created_by: ?string, created_at: string, updated_at: string, sending_at: ?string, sent_at: ?string, recipients: ?int}
     */
    private function issue(array $row): array
    {
        $text = static fn (string $key): string => \is_string($row[$key] ?? null) ? $row[$key] : '';
        $maybe = static fn (string $key): ?string => \is_string($row[$key] ?? null) ? $row[$key] : null;

        return [
            'id' => $text('id'),
            'subject' => $text('subject'),
            'body' => $text('body'),
            'status' => $text('status'),
            'created_by' => $maybe('created_by'),
            'created_at' => $text('created_at'),
            'updated_at' => $text('updated_at'),
            'sending_at' => $maybe('sending_at'),
            'sent_at' => $maybe('sent_at'),
            'recipients' => is_numeric($row['recipients'] ?? null) ? (int) $row['recipients'] : null,
        ];
    }
}
