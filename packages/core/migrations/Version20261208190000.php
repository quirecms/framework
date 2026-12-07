<?php

declare(strict_types=1);

namespace Quire\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep requests for a person\'s data, and the key that fingerprints email addresses';
    }

    public function up(Schema $schema): void
    {
        // A key of the site's own, made here, so it's in backups and survives a change of the app secret:
        // fingerprints of addresses made with it must stay comparable for as long as they're kept.
        $this->addSql('CREATE TABLE quire.site_key (name VARCHAR(64) NOT NULL, value BYTEA NOT NULL, PRIMARY KEY (name))');
        $this->addSql("INSERT INTO quire.site_key (name, value) VALUES ('personal_data', decode(?, 'hex'))", [bin2hex(random_bytes(32))]);

        // The address is kept only while a request is open; then only its fingerprint stays.
        $this->addSql(<<<'SQL'
            CREATE TABLE quire.personal_data_request (
                id UUID DEFAULT uuidv7() NOT NULL,
                kind VARCHAR(16) NOT NULL,
                email TEXT DEFAULT NULL,
                email_hmac BYTEA NOT NULL,
                status VARCHAR(32) NOT NULL,
                verified_by VARCHAR(32) DEFAULT NULL,
                verification_note TEXT DEFAULT NULL,
                created_by UUID DEFAULT NULL,
                created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL,
                confirmed_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL,
                completed_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL,
                progress JSONB DEFAULT '{}' NOT NULL,
                confirm_hash BYTEA DEFAULT NULL,
                download_hash BYTEA DEFAULT NULL,
                export_object_id UUID DEFAULT NULL,
                export_downloads INT DEFAULT 0 NOT NULL,
                export_expires_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL,
                PRIMARY KEY (id),
                CONSTRAINT personal_data_request_kind_check CHECK (kind IN ('export', 'erase')),
                CONSTRAINT personal_data_request_status_check CHECK (status IN ('awaiting_confirmation', 'confirmed', 'running', 'needs_admin', 'done', 'failed', 'expired', 'closed')),
                CONSTRAINT personal_data_request_verified_check CHECK (verified_by IS NULL OR verified_by IN ('email_link', 'admin_checked', 'operator')),
                CONSTRAINT personal_data_request_email_check CHECK (email IS NOT NULL OR status IN ('done', 'failed', 'expired', 'closed')),
                CONSTRAINT personal_data_request_creator_fk FOREIGN KEY (created_by) REFERENCES quire.app_user (id) ON DELETE SET NULL,
                CONSTRAINT personal_data_request_export_fk FOREIGN KEY (export_object_id) REFERENCES quire.storage_object (id) ON DELETE SET NULL
            )
            SQL);
        $this->addSql('CREATE INDEX personal_data_request_status_idx ON quire.personal_data_request (status, created_at)');
        $this->addSql('CREATE INDEX personal_data_request_hmac_idx ON quire.personal_data_request (email_hmac)');

        // Finding a person's data by address: tokens of emailed links name addresses without accounts.
        $this->addSql('CREATE INDEX user_token_email_idx ON quire.user_token (lower(email)) WHERE email IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX quire.user_token_email_idx');
        $this->addSql('DROP TABLE quire.personal_data_request');
        $this->addSql('DROP TABLE quire.site_key');
    }
}
