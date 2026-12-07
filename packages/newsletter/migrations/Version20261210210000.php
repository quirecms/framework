<?php

declare(strict_types=1);

namespace Quire\Newsletter\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the newsletter\'s issues, who each was sent to, and the links that unsubscribe them';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE quire.newsletter_issue (
                id UUID DEFAULT uuidv7() NOT NULL,
                subject TEXT NOT NULL,
                body TEXT NOT NULL,
                status TEXT NOT NULL,
                created_by UUID DEFAULT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                sending_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                sent_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                recipients INT DEFAULT NULL,
                PRIMARY KEY (id),
                CONSTRAINT newsletter_issue_status_check CHECK (status IN ('draft', 'sending', 'sent'))
            )
            SQL);

        // One row per issue and subscriber, made when the issue is sent; kept while the subscriber is
        $this->addSql(<<<'SQL'
            CREATE TABLE quire.newsletter_delivery (
                id UUID DEFAULT uuidv7() NOT NULL,
                issue_id UUID NOT NULL,
                subscriber_id UUID NOT NULL,
                claimed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                sent_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                skipped_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                PRIMARY KEY (id),
                CONSTRAINT newsletter_delivery_issue_fk FOREIGN KEY (issue_id) REFERENCES quire.newsletter_issue (id) ON DELETE CASCADE,
                CONSTRAINT newsletter_delivery_subscriber_fk FOREIGN KEY (subscriber_id) REFERENCES quire.newsletter_subscriber (id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX newsletter_delivery_issue_subscriber_idx ON quire.newsletter_delivery (issue_id, subscriber_id)');
        $this->addSql('CREATE INDEX newsletter_delivery_subscriber_idx ON quire.newsletter_delivery (subscriber_id)');

        // Each mail's own unsubscribe link, its secret kept only as a hash. A mail sent again gets one more,
        // and the first keeps working; they go with their delivery, so they work while the subscriber exists.
        $this->addSql(<<<'SQL'
            CREATE TABLE quire.newsletter_unsubscribe (
                id UUID DEFAULT uuidv7() NOT NULL,
                delivery_id UUID NOT NULL,
                selector TEXT NOT NULL,
                verifier_hash BYTEA NOT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT newsletter_unsubscribe_delivery_fk FOREIGN KEY (delivery_id) REFERENCES quire.newsletter_delivery (id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX newsletter_unsubscribe_selector_idx ON quire.newsletter_unsubscribe (selector)');
        $this->addSql('CREATE INDEX newsletter_unsubscribe_delivery_idx ON quire.newsletter_unsubscribe (delivery_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE quire.newsletter_unsubscribe');
        $this->addSql('DROP TABLE quire.newsletter_delivery');
        $this->addSql('DROP TABLE quire.newsletter_issue');
    }
}
