<?php

declare(strict_types=1);

namespace Quire\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the schema changes made in the admin, as revisions';
    }

    public function up(Schema $schema): void
    {
        // Append-only: every change to the admin's schema is a revision with the full state after it. The
        // build compiles the head's documents after the site's own extend.php.
        $this->addSql(<<<'SQL'
            CREATE TABLE quire.schema_revision (
                id UUID DEFAULT uuidv7() NOT NULL,
                base_id UUID DEFAULT NULL,
                author_id UUID DEFAULT NULL,
                status VARCHAR(16) NOT NULL,
                documents JSONB NOT NULL,
                steps JSONB NOT NULL,
                note TEXT DEFAULT NULL,
                created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL,
                applied_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL,
                PRIMARY KEY (id),
                CONSTRAINT schema_revision_status_check CHECK (status IN ('applying', 'applied', 'failed', 'superseded')),
                CONSTRAINT schema_revision_documents_check CHECK (jsonb_typeof(documents) = 'array'),
                CONSTRAINT schema_revision_base_fk FOREIGN KEY (base_id) REFERENCES quire.schema_revision (id) ON DELETE RESTRICT,
                CONSTRAINT schema_revision_author_fk FOREIGN KEY (author_id) REFERENCES quire.app_user (id) ON DELETE SET NULL
            )
            SQL);
        // The applied revision: one row at most. No row means no admin layer.
        $this->addSql(<<<'SQL'
            CREATE TABLE quire.schema_head (
                singleton BOOLEAN DEFAULT TRUE NOT NULL,
                revision_id UUID NOT NULL,
                PRIMARY KEY (singleton),
                CONSTRAINT schema_head_singleton_check CHECK (singleton),
                CONSTRAINT schema_head_revision_fk FOREIGN KEY (revision_id) REFERENCES quire.schema_revision (id) ON DELETE RESTRICT
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE quire.schema_head');
        $this->addSql('DROP TABLE quire.schema_revision');
    }
}
