<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216020000 extends AbstractMigration
{
    private const OPERATIONS = "'created', 'updated', 'moved', 'placement_added', 'placement_removed', 'archived', 'restored', 'subtask_created', 'subtask_linked', 'subtask_unlinked', 'relation_added', 'relation_removed'";
    private const GLOBAL = "'updated', 'archived', 'restored', 'subtask_created', 'subtask_linked', 'subtask_unlinked', 'relation_added', 'relation_removed'";

    public function getDescription(): string
    {
        return 'Store task completion independently of placements and archive';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE task ADD COLUMN completed BOOLEAN NOT NULL DEFAULT FALSE');
        $this->historyChecks(", 'completion_changed'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                PERFORM pg_advisory_xact_lock(1870111, 6);
                LOCK TABLE task, task_history IN ACCESS EXCLUSIVE MODE;
                IF EXISTS (SELECT 1 FROM task WHERE completed)
                    OR EXISTS (SELECT 1 FROM task_history WHERE operation = 'completion_changed') THEN
                    RAISE EXCEPTION 'SA-120 rollback refused: completion marks or their history still exist';
                END IF;
            END $$;
            SQL);
        $this->historyChecks('');
        $this->addSql('ALTER TABLE task DROP COLUMN completed');
    }

    private function historyChecks(string $completion): void
    {
        $this->addSql('ALTER TABLE task_history
            DROP CONSTRAINT task_history_operation_check,
            DROP CONSTRAINT task_history_project_check,
            ADD CONSTRAINT task_history_operation_check CHECK (operation IN ('.self::OPERATIONS.$completion.')),
            ADD CONSTRAINT task_history_project_check CHECK ((project_id IS NULL) = (operation IN ('.self::GLOBAL.$completion.')))');
    }
}

