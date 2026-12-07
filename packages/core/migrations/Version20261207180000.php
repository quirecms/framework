<?php

declare(strict_types=1);

namespace Quire\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the stored files that content, its revisions and its pending changes use';
    }

    public function up(Schema $schema): void
    {
        // Fields whose type holds stored files name them in the owner's fields; this table holds the same
        // references, so the database refuses a reference to an object that doesn't exist, and the storage
        // collector, which counts every foreign key to quire.storage_object, never deletes a used file.
        // Each row has one owner: the item, one of its revisions, or one of its pending changes.
        $this->addSql(<<<'SQL'
            CREATE TABLE quire.content_object (
                content_id UUID DEFAULT NULL,
                revision_id UUID DEFAULT NULL,
                pending_revision_id UUID DEFAULT NULL,
                field VARCHAR(64) NOT NULL,
                object_id UUID NOT NULL,
                CONSTRAINT content_object_one_owner CHECK (num_nonnulls(content_id, revision_id, pending_revision_id) = 1),
                CONSTRAINT content_object_unique UNIQUE NULLS NOT DISTINCT (content_id, revision_id, pending_revision_id, field, object_id),
                CONSTRAINT content_object_content_fk FOREIGN KEY (content_id) REFERENCES quire.content (id) ON DELETE CASCADE,
                CONSTRAINT content_object_revision_fk FOREIGN KEY (revision_id) REFERENCES quire.content_revision (id) ON DELETE CASCADE,
                CONSTRAINT content_object_pending_fk FOREIGN KEY (pending_revision_id) REFERENCES quire.content_pending_revision (id) ON DELETE CASCADE,
                CONSTRAINT content_object_object_fk FOREIGN KEY (object_id) REFERENCES quire.storage_object (id) ON DELETE RESTRICT
            )
            SQL);
        $this->addSql('CREATE INDEX content_object_object_idx ON quire.content_object (object_id)');
        $this->addSql('CREATE INDEX content_object_revision_idx ON quire.content_object (revision_id) WHERE revision_id IS NOT NULL');
        $this->addSql('CREATE INDEX content_object_pending_idx ON quire.content_object (pending_revision_id) WHERE pending_revision_id IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE quire.content_object');
    }
}
