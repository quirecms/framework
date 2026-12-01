<?php

declare(strict_types=1);

namespace Quire\Privacy\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201181000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Consent times come from Quire\'s clock: the database no longer fills them in';
    }

    public function up(Schema $schema): void
    {
        // Without a default, a write that leaves the time out fails rather than taking the database's time.
        $this->addSql('ALTER TABLE quire.quire_privacy_declaration ALTER COLUMN first_seen_at DROP DEFAULT');
        $this->addSql('ALTER TABLE quire.quire_privacy_consent ALTER COLUMN created_at DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quire.quire_privacy_declaration ALTER COLUMN first_seen_at SET DEFAULT now()');
        $this->addSql('ALTER TABLE quire.quire_privacy_consent ALTER COLUMN created_at SET DEFAULT now()');
    }
}
