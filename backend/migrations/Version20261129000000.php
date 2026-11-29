<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store a revocable personal API token hash for each account';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD api_token_hash VARCHAR(64) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_app_user_api_token_hash ON app_user (api_token_hash)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user DROP api_token_hash');
    }
}
