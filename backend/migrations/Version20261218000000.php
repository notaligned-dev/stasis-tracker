<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add decimal, member, choice and duration task fields without rewriting existing values';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE project_task_field DROP CONSTRAINT project_task_field_type_check');
        $this->addSql("ALTER TABLE project_task_field ALTER COLUMN type TYPE VARCHAR(8), ADD COLUMN options JSONB NOT NULL DEFAULT '[]'");
        $this->addSql("ALTER TABLE project_task_field ADD CONSTRAINT project_task_field_type_check CHECK (type IN ('text', 'date', 'number', 'member', 'choice', 'duration'))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('LOCK TABLE project_task_field, task_history IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM project_task_field WHERE type NOT IN ('text', 'date'))
                    OR EXISTS (
                        SELECT 1 FROM task_history
                        WHERE old_values->'field'->>'type' IN ('number', 'member', 'choice', 'duration')
                           OR new_values->'field'->>'type' IN ('number', 'member', 'choice', 'duration')
                    ) THEN
                    RAISE EXCEPTION 'SA-119 rollback refused: new field definitions or history exist';
                END IF;
            END $$;
            SQL);
        $this->addSql('ALTER TABLE project_task_field DROP CONSTRAINT project_task_field_type_check, DROP COLUMN options, ALTER COLUMN type TYPE VARCHAR(4)');
        $this->addSql("ALTER TABLE project_task_field ADD CONSTRAINT project_task_field_type_check CHECK (type IN ('text', 'date'))");
    }
}
