<?php

declare(strict_types=1);

namespace Quire\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201180000 extends AbstractMigration
{
    /** Columns whose time Quire now writes from its clock, rather than the database's */
    private const array COLUMNS = [
        'content' => ['created_at', 'updated_at'],
        'content_revision' => ['created_at'],
        'permalink_history' => ['replaced_at'],
        'redirect' => ['created_at'],
        'app_user' => ['created_at', 'updated_at'],
        'user_identity' => ['created_at'],
        'user_token' => ['created_at'],
        'storage_object' => ['created_at', 'stored_at'],
        'content_pending_revision' => ['created_at', 'updated_at'],
        'content_revision_review' => ['created_at'],
        'job_worker' => ['started_at', 'seen_at'],
        'audit_entry' => ['occurred_at', 'last_at'],
        'content_check_run' => ['checked_at'],
        'backup_run' => ['finished_at'],
        'content_revision_comment' => ['created_at'],
        'user_preference' => ['updated_at'],
        'content_public_change' => ['published_at'],
    ];

    public function getDescription(): string
    {
        return 'Times come from Quire\'s clock: the database no longer fills them in';
    }

    public function up(Schema $schema): void
    {
        // Without a default, a write that leaves a time out fails rather than taking the database's time.
        // content_path_history.changed_at keeps its default: a trigger writes it, when a path changes.
        foreach (self::COLUMNS as $table => $columns) {
            $this->addSql(\sprintf('ALTER TABLE quire.%s %s', $table, implode(', ', array_map(static fn (string $column): string => \sprintf('ALTER COLUMN %s DROP DEFAULT', $column), $columns))));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            $this->addSql(\sprintf('ALTER TABLE quire.%s %s', $table, implode(', ', array_map(static fn (string $column): string => \sprintf('ALTER COLUMN %s SET DEFAULT now()', $column), $columns))));
        }
    }
}
