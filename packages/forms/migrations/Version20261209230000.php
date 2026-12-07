<?php

declare(strict_types=1);

namespace Quire\Forms\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the download links forms mail, each for one submission and one file';
    }

    public function up(Schema $schema): void
    {
        // The link's secret is kept only as a hash: the selector finds it, the verifier proves it
        $this->addSql(<<<'SQL'
            CREATE TABLE quire.forms_link (
                id UUID DEFAULT uuidv7() NOT NULL,
                submission_id UUID NOT NULL,
                selector TEXT NOT NULL,
                verifier_hash BYTEA NOT NULL,
                content_id UUID NOT NULL,
                field TEXT NOT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                expires_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                uses INT DEFAULT 0 NOT NULL,
                max_uses INT NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT forms_link_submission_fk FOREIGN KEY (submission_id) REFERENCES quire.forms_submission (id) ON DELETE CASCADE,
                CONSTRAINT forms_link_uses_check CHECK (uses >= 0 AND uses <= max_uses)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX forms_link_selector_idx ON quire.forms_link (selector)');
        $this->addSql('CREATE INDEX forms_link_submission_idx ON quire.forms_link (submission_id, created_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE quire.forms_link');
    }
}
