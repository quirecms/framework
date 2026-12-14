<?php

declare(strict_types=1);

namespace Quire\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remember since when a stored file has been unused';
    }

    public function up(Schema $schema): void
    {
        // NULL: in use, or not found unused yet. What's unused today counts from the collector's next run.
        $this->addSql('ALTER TABLE quire.storage_object ADD unused_since TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quire.storage_object DROP unused_since');
    }
}
