<?php

declare(strict_types=1);

namespace Quire\PersonalData\Internal;

use Doctrine\DBAL\Connection;
use Quire\PersonalData\EmailAddress;
use Quire\PersonalData\ErasePage;
use Quire\PersonalData\ExportGroup;
use Quire\PersonalData\ExportPage;
use Quire\PersonalData\PersonalDataEraserInterface;
use Quire\PersonalData\PersonalDataExporterInterface;

/**
 * The person's account and what's tied to it: profile, sign-ins, preferences, activity in the admin,
 * authorship and review comments; and emailed links sent to the address without an account.
 *
 * Accounts aren't erased here: deleting one needs an admin to choose who gets its content, so the
 * request stays open for them.
 *
 * @internal
 */
final readonly class AccountData implements PersonalDataExporterInterface, PersonalDataEraserInterface
{
    public const string ID = 'quire.accounts';

    /** Rows per group and page: an admin's activity can be long */
    private const int PAGE = 500;

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'Account';
    }

    public function export(EmailAddress $email, int $page): ExportPage
    {
        $userId = $this->userId($email);
        $offset = ($page - 1) * self::PAGE;
        $groups = [];

        if (1 === $page) {
            if (null !== $userId) {
                $groups[] = new ExportGroup('Profile', $this->rows('SELECT username, display_name, email, array_to_string(roles, \', \') AS roles, status, created_at, last_login_at FROM quire.app_user WHERE id = ?', [$userId]));
                $groups[] = new ExportGroup('Sign-ins with other services', $this->rows('SELECT provider, subject, created_at, last_used_at FROM quire.user_identity WHERE user_id = ? ORDER BY created_at', [$userId]));
                $groups[] = new ExportGroup('Preferences', $this->rows('SELECT name, value::text AS value, updated_at FROM quire.user_preference WHERE user_id = ? ORDER BY name', [$userId]));
            }

            $groups[] = new ExportGroup('Emailed links', $this->rows('SELECT purpose, created_at, expires_at FROM quire.user_token WHERE lower(email) = ? OR user_id = ? ORDER BY created_at', [$email->value, $userId]));
        }

        if (null === $userId) {
            return new ExportPage(array_values(array_filter($groups, static fn (ExportGroup $g): bool => [] !== $g->items)));
        }

        // What they did, and what was done to their account: the kind and ID of what it was about, never
        // its label or details, which can name other people.
        $activity = $this->rows('SELECT occurred_at, action, subject_type, subject_id FROM quire.audit_entry WHERE actor_id = ? ORDER BY occurred_at, id LIMIT ? OFFSET ?', [$userId, self::PAGE, $offset]);
        $about = $this->rows("SELECT occurred_at, action FROM quire.audit_entry WHERE subject_type = 'user' AND subject_id = ? AND actor_id IS DISTINCT FROM ? ORDER BY occurred_at, id LIMIT ? OFFSET ?", [$userId, $userId, self::PAGE, $offset]);
        $authored = $this->rows('SELECT id, type, title, status, created_at, published_at FROM quire.content WHERE author_id = ? ORDER BY created_at, id LIMIT ? OFFSET ?', [$userId, self::PAGE, $offset]);
        $comments = $this->rows('SELECT p.content_id AS item, c.created_at, c.body FROM quire.content_revision_comment c JOIN quire.content_pending_revision p ON p.id = c.pending_revision_id WHERE c.author_id = ? ORDER BY c.created_at, c.id LIMIT ? OFFSET ?', [$userId, self::PAGE, $offset]);

        $groups[] = new ExportGroup('Activity in the admin', $activity);
        $groups[] = new ExportGroup('Changes to the account by others', $about);
        $groups[] = new ExportGroup('Content they are the author of', $authored);
        $groups[] = new ExportGroup('Review comments', $comments);
        $done = max(\count($activity), \count($about), \count($authored), \count($comments)) < self::PAGE;

        return new ExportPage(array_values(array_filter($groups, static fn (ExportGroup $g): bool => [] !== $g->items)), $done);
    }

    public function erase(EmailAddress $email, int $page): ErasePage
    {
        return $this->connection->transactional(function () use ($email): ErasePage {
            $removed = $this->connection->executeStatement('DELETE FROM quire.user_token WHERE lower(email) = ? AND user_id IS NULL', [$email->value]);

            if (null === $this->userId($email)) {
                return new ErasePage(\is_int($removed) ? $removed : (int) $removed);
            }

            return new ErasePage(
                \is_int($removed) ? $removed : (int) $removed,
                retained: 1,
                reasons: ['The account is kept until an admin deletes it under People, where its content is given to someone else or left without an author.'],
                needsAdmin: true,
            );
        });
    }

    /**
     * The account with the address, if any.
     */
    public function userId(EmailAddress $email): ?string
    {
        $id = $this->connection->fetchOne('SELECT id FROM quire.app_user WHERE lower(email) = ?', [$email->value]);

        return \is_string($id) ? $id : null;
    }

    /**
     * @param list<mixed> $parameters
     *
     * @return list<array<string, string|int|float|bool|null>>
     */
    private function rows(string $sql, array $parameters): array
    {
        $rows = [];

        foreach ($this->connection->fetchAllAssociative($sql, $parameters) as $row) {
            $rows[] = array_map(static fn (mixed $value): string|int|float|bool|null => \is_scalar($value) || null === $value ? $value : json_encode($value, \JSON_THROW_ON_ERROR), $row);
        }

        return $rows;
    }
}
