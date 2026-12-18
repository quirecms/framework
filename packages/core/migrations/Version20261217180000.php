<?php

declare(strict_types=1);

namespace Quire\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the site\'s menus: what visitors see, and the draft people edit';
    }

    public function up(Schema $schema): void
    {
        // By the menu's name, not the theme's: another theme that draws a menu of the same name shows it.
        // published NULL: never published, so the theme's default shows. draft_history holds the drafts
        // each change replaced, newest last, with who made the change, to undo them.
        $this->addSql(<<<'SQL'
            CREATE TABLE quire.navigation_menu (
                name VARCHAR(32) NOT NULL PRIMARY KEY,
                published JSONB DEFAULT NULL,
                published_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL,
                published_by UUID DEFAULT NULL,
                draft JSONB DEFAULT NULL,
                draft_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL,
                draft_by UUID DEFAULT NULL,
                draft_history JSONB NOT NULL DEFAULT '[]',
                version INTEGER NOT NULL DEFAULT 0,
                CONSTRAINT navigation_menu_published_by_fk FOREIGN KEY (published_by) REFERENCES quire.app_user (id) ON DELETE SET NULL,
                CONSTRAINT navigation_menu_draft_by_fk FOREIGN KEY (draft_by) REFERENCES quire.app_user (id) ON DELETE SET NULL
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE quire.navigation_menu');
    }
}
