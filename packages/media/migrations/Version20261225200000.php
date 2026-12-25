<?php

declare(strict_types=1);

namespace Quire\Media\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep files in a library, for several items to use';
    }

    public function up(Schema $schema): void
    {
        // One row for each file in the library. Stored files are named after their content, so the object is
        // the key: the same file can't be in it twice. The foreign keys keep the file from being collected,
        // also while it's in the trash. "alt" has the image's description by language.
        $this->addSql(<<<'SQL'
            CREATE TABLE quire.media_file (
                object_id UUID NOT NULL,
                name TEXT NOT NULL,
                width INT DEFAULT NULL,
                height INT DEFAULT NULL,
                alt JSONB DEFAULT '{}' NOT NULL,
                thumbnail_id UUID DEFAULT NULL,
                added_by UUID DEFAULT NULL,
                added_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                trashed_by UUID DEFAULT NULL,
                trashed_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL,
                PRIMARY KEY (object_id),
                CONSTRAINT media_file_object_fk FOREIGN KEY (object_id) REFERENCES quire.storage_object (id) ON DELETE RESTRICT,
                CONSTRAINT media_file_thumbnail_fk FOREIGN KEY (thumbnail_id) REFERENCES quire.storage_object (id) ON DELETE RESTRICT,
                CONSTRAINT media_file_added_by_fk FOREIGN KEY (added_by) REFERENCES quire.app_user (id) ON DELETE SET NULL,
                CONSTRAINT media_file_trashed_by_fk FOREIGN KEY (trashed_by) REFERENCES quire.app_user (id) ON DELETE SET NULL
            )
            SQL);
        $this->addSql('CREATE INDEX media_file_added_idx ON quire.media_file (added_at DESC, object_id DESC)');
        $this->addSql('CREATE INDEX media_file_trashed_idx ON quire.media_file (trashed_at) WHERE trashed_at IS NOT NULL');
        $this->addSql('CREATE INDEX media_file_thumbnail_idx ON quire.media_file (thumbnail_id) WHERE thumbnail_id IS NOT NULL');
        $this->addSql('CREATE INDEX media_file_added_by_idx ON quire.media_file (added_by)');
        $this->addSql('CREATE INDEX media_file_trashed_by_idx ON quire.media_file (trashed_by)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE quire.media_file');
    }
}
