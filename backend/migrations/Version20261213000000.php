<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add task deadlines, project field definitions and shared task values';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE task ADD COLUMN deadline DATE DEFAULT NULL');
        $this->addSql(<<<'SQL'
            CREATE TABLE project_task_field (
                id INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                project_id INT NOT NULL REFERENCES project (id) ON DELETE CASCADE,
                name VARCHAR(255) NOT NULL,
                type VARCHAR(4) NOT NULL CHECK (type IN ('text', 'date'))
            )
            SQL);
        $this->addSql('CREATE INDEX idx_project_task_field_project ON project_task_field (project_id, id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE task_field_value (
                task_id INT NOT NULL REFERENCES task (id) ON DELETE CASCADE,
                field_id INT NOT NULL REFERENCES project_task_field (id) ON DELETE CASCADE,
                value TEXT NOT NULL,
                PRIMARY KEY (task_id, field_id)
            )
            SQL);
        $this->addSql('CREATE INDEX idx_task_field_value_field ON task_field_value (field_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE task_field_value');
        $this->addSql('DROP TABLE project_task_field');
        $this->addSql('ALTER TABLE task DROP COLUMN deadline');
    }
}
