<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add optional account email, one-time account links and a recovery mail queue';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD email VARCHAR(254) DEFAULT NULL,
            ADD password_changed_us BIGINT DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_app_user_email ON app_user (email)');
        $this->addSql("CREATE TABLE account_link (
            token_hash VARCHAR(64) PRIMARY KEY,
            purpose VARCHAR(8) NOT NULL,
            user_id INT REFERENCES app_user (id) ON DELETE CASCADE,
            email VARCHAR(254),
            expires_at TIMESTAMP WITH TIME ZONE NOT NULL,
            CHECK ((purpose = 'invite' AND email IS NOT NULL AND user_id IS NULL)
                OR (purpose = 'reset' AND user_id IS NOT NULL AND email IS NULL))
        )");
        $this->addSql('CREATE INDEX account_link_user_idx ON account_link (user_id)');
        $this->addSql('CREATE INDEX account_link_expires_idx ON account_link (expires_at)');
        $this->addSql('CREATE TABLE account_recovery_job (
            email VARCHAR(254) PRIMARY KEY,
            requested_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT clock_timestamp()
        )');
        $this->addSql('CREATE TABLE account_recovery_rate (
            bucket BIGINT NOT NULL,
            key_hash VARCHAR(64) NOT NULL,
            attempts SMALLINT NOT NULL,
            PRIMARY KEY (bucket, key_hash)
        )');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE account_recovery_rate, account_recovery_job, account_link');
        $this->addSql('ALTER TABLE app_user DROP email, DROP password_changed_us');
    }
}

