<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add one-level task relationships and visibility for relationship history';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE task_subtask (
            child_id INT PRIMARY KEY REFERENCES task (id) ON DELETE CASCADE,
            parent_id INT NOT NULL REFERENCES task (id) ON DELETE CASCADE,
            CHECK (child_id <> parent_id)
        )');
        $this->addSql('CREATE INDEX task_subtask_parent_idx ON task_subtask (parent_id, child_id)');
        $this->addSql('ALTER TABLE task_history ADD related_task_id INT DEFAULT NULL');
        $this->historyChecks(true);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                LOCK TABLE task_subtask, task_history IN ACCESS EXCLUSIVE MODE;
                IF EXISTS (SELECT 1 FROM task_subtask) OR EXISTS (SELECT 1 FROM task_history WHERE operation IN ('subtask_created', 'subtask_linked', 'subtask_unlinked')) THEN
                    RAISE EXCEPTION 'SA-6 rollback refused: relationships or relationship history still exist';
                END IF;
            END $$;
            SQL);
        $this->historyChecks(false);
        $this->addSql('ALTER TABLE task_history DROP related_task_id');
        $this->addSql('DROP TABLE task_subtask');
    }

    private function historyChecks(bool $subtasks): void
    {
        $base = "'created', 'updated', 'moved', 'placement_added', 'placement_removed', 'archived', 'restored'";
        $related = $subtasks ? ", 'subtask_linked', 'subtask_unlinked'" : '';
        $internal = $subtasks ? ", 'subtask_created'" : '';
        $this->addSql("ALTER TABLE task_history
            DROP CONSTRAINT task_history_operation_check,
            DROP CONSTRAINT task_history_project_check,
            DROP CONSTRAINT task_history_old_values_check,
            DROP CONSTRAINT task_history_new_values_check,
            ADD CONSTRAINT task_history_operation_check CHECK (operation IN ($base$related$internal)),
            ADD CONSTRAINT task_history_project_check CHECK ((project_id IS NULL) = (operation IN ('updated', 'archived', 'restored'$related$internal))),
            ADD CONSTRAINT task_history_old_values_check CHECK ((old_values IS NULL) = (operation IN ('created', 'placement_added', 'archived', 'restored'$related$internal))),
            ADD CONSTRAINT task_history_new_values_check CHECK ((new_values IS NULL) = (operation IN ('placement_removed', 'archived', 'restored'$related)))");
    }
}
