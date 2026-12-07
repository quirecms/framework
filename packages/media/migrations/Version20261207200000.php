<?php

declare(strict_types=1);

namespace Quire\Media\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record who uploaded which file, for as long as an upload may still be used';
    }

    public function up(Schema $schema): void
    {
        // A save may refer to a file the item already uses, or to one the same person uploaded recently:
        // these rows are the recent uploads. They keep the file from being collected until they're pruned.
        $this->addSql(<<<'SQL'
            CREATE TABLE quire.media_upload (
                object_id UUID NOT NULL,
                user_id UUID DEFAULT NULL,
                name TEXT NOT NULL,
                width INT DEFAULT NULL,
                height INT DEFAULT NULL,
                uploaded_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                CONSTRAINT media_upload_object_fk FOREIGN KEY (object_id) REFERENCES quire.storage_object (id) ON DELETE RESTRICT,
                CONSTRAINT media_upload_user_fk FOREIGN KEY (user_id) REFERENCES quire.app_user (id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX media_upload_object_idx ON quire.media_upload (object_id)');
        $this->addSql('CREATE INDEX media_upload_user_idx ON quire.media_upload (user_id, uploaded_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE quire.media_upload');
    }
}
