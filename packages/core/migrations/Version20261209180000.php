<?php

declare(strict_types=1);

namespace Quire\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Let a content item have no page of its own, or one its type doesn\'t give';
    }

    public function up(Schema $schema): void
    {
        // NULL follows the type's default, so existing items keep their pages without a backfill.
        $this->addSql('ALTER TABLE quire.content ADD has_page BOOLEAN DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quire.content DROP has_page');
    }
}
