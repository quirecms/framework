<?php

declare(strict_types=1);

namespace Quire\Newsletter\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the addresses the newsletter mails no more, and the credentials of its mail provider\'s webhook';
    }

    public function up(Schema $schema): void
    {
        // A keyed hash of the address, never the address: it can be matched, not read
        $this->addSql(<<<'SQL'
            CREATE TABLE quire.newsletter_suppression (
                hash BYTEA NOT NULL,
                reason TEXT NOT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (hash),
                CONSTRAINT newsletter_suppression_reason_check CHECK (reason IN ('bounce', 'complaint'))
            )
            SQL);

        // The secret is kept only as a hash
        $this->addSql(<<<'SQL'
            CREATE TABLE quire.newsletter_webhook (
                provider TEXT NOT NULL,
                username TEXT NOT NULL,
                secret_hash BYTEA NOT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                last_event_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                PRIMARY KEY (provider)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE quire.newsletter_webhook');
        $this->addSql('DROP TABLE quire.newsletter_suppression');
    }
}
