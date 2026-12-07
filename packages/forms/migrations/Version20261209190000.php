<?php

declare(strict_types=1);

namespace Quire\Forms\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep forms\' submissions, each with the version of the form it was sent with';
    }

    public function up(Schema $schema): void
    {
        // A form as it was when a submission was sent: its labels and what its fields' values are kept
        // for, so a submission shows and expires as the visitor was told, whatever the form is now.
        $this->addSql(<<<'SQL'
            CREATE TABLE quire.forms_version (
                id TEXT NOT NULL,
                form TEXT NOT NULL,
                document_id UUID DEFAULT NULL,
                schema_revision_id UUID DEFAULT NULL,
                definition JSONB NOT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        // Values by field ID, so a renamed field's values stay where they are
        $this->addSql(<<<'SQL'
            CREATE TABLE quire.forms_submission (
                id UUID DEFAULT uuidv7() NOT NULL,
                form TEXT NOT NULL,
                version_id TEXT NOT NULL,
                "values" JSONB NOT NULL,
                subject_email TEXT DEFAULT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT forms_submission_version_fk FOREIGN KEY (version_id) REFERENCES quire.forms_version (id) ON DELETE RESTRICT
            )
            SQL);
        $this->addSql('CREATE INDEX forms_submission_form_idx ON quire.forms_submission (form, created_at)');
        $this->addSql('CREATE INDEX forms_submission_subject_idx ON quire.forms_submission (lower(subject_email)) WHERE subject_email IS NOT NULL');
        $this->addSql('CREATE INDEX forms_submission_version_idx ON quire.forms_submission (version_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE quire.forms_submission');
        $this->addSql('DROP TABLE quire.forms_version');
    }
}
