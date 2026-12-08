<?php

declare(strict_types=1);

namespace Quire\Newsletter\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the newsletter\'s subscribers, and the links that confirm them';
    }

    public function up(Schema $schema): void
    {
        // One row per address; "wording" is what the visitor agreed to (a form's version ID, or the signup's text)
        $this->addSql(<<<'SQL'
            CREATE TABLE quire.newsletter_subscriber (
                id UUID DEFAULT uuidv7() NOT NULL,
                email TEXT NOT NULL,
                status TEXT NOT NULL,
                source TEXT NOT NULL,
                wording TEXT NOT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                last_link_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                confirmed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                unsubscribed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                PRIMARY KEY (id),
                CONSTRAINT newsletter_subscriber_status_check CHECK (status IN ('pending', 'subscribed', 'unsubscribed')),
                CONSTRAINT newsletter_subscriber_email_check CHECK (email = lower(email))
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX newsletter_subscriber_email_idx ON quire.newsletter_subscriber (email)');

        // A confirm link's secret is kept only as a hash: the selector finds it, the verifier proves it
        $this->addSql(<<<'SQL'
            CREATE TABLE quire.newsletter_confirmation (
                id UUID DEFAULT uuidv7() NOT NULL,
                subscriber_id UUID NOT NULL,
                selector TEXT NOT NULL,
                verifier_hash BYTEA NOT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                expires_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT newsletter_confirmation_subscriber_fk FOREIGN KEY (subscriber_id) REFERENCES quire.newsletter_subscriber (id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX newsletter_confirmation_selector_idx ON quire.newsletter_confirmation (selector)');
        $this->addSql('CREATE INDEX newsletter_confirmation_subscriber_idx ON quire.newsletter_confirmation (subscriber_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE quire.newsletter_confirmation');
        $this->addSql('DROP TABLE quire.newsletter_subscriber');
    }
}
