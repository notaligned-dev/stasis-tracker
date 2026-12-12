<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the association of a previously filled task field when its value is cleared';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE task_field_value ALTER COLUMN value DROP NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM task_field_value WHERE value IS NULL');
        $this->addSql('ALTER TABLE task_field_value ALTER COLUMN value SET NOT NULL');
    }
}
