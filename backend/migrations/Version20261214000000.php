<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Archive a task while retaining all of its placements and history';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE task ADD archived_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE task_history DROP CONSTRAINT task_history_operation_check, DROP CONSTRAINT task_history_check,
            DROP CONSTRAINT task_history_check1, DROP CONSTRAINT task_history_check2');
        $this->addSql("ALTER TABLE task_history
            ADD CONSTRAINT task_history_operation_check CHECK (operation IN ('created', 'updated', 'moved', 'placement_added', 'placement_removed', 'archived', 'restored')),
            ADD CONSTRAINT task_history_project_check CHECK ((project_id IS NULL) = (operation IN ('updated', 'archived', 'restored'))),
            ADD CONSTRAINT task_history_old_values_check CHECK ((old_values IS NULL) = (operation IN ('created', 'placement_added', 'archived', 'restored'))),
            ADD CONSTRAINT task_history_new_values_check CHECK ((new_values IS NULL) = (operation IN ('placement_removed', 'archived', 'restored')))");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(false !== $this->connection->fetchOne("SELECT 1 FROM task_history WHERE operation IN ('archived', 'restored') LIMIT 1"),
            'Reverting would discard archive history. Restore a pre-migration backup instead.');
        $this->addSql('ALTER TABLE task DROP archived_at');
        $this->addSql('ALTER TABLE task_history DROP CONSTRAINT task_history_operation_check, DROP CONSTRAINT task_history_project_check,
            DROP CONSTRAINT task_history_old_values_check, DROP CONSTRAINT task_history_new_values_check');
        $this->addSql("ALTER TABLE task_history
            ADD CONSTRAINT task_history_operation_check CHECK (operation IN ('created', 'updated', 'moved', 'placement_added', 'placement_removed')),
            ADD CONSTRAINT task_history_check CHECK ((project_id IS NULL) = (operation = 'updated')),
            ADD CONSTRAINT task_history_check1 CHECK ((old_values IS NULL) = (operation IN ('created', 'placement_added'))),
            ADD CONSTRAINT task_history_check2 CHECK ((new_values IS NULL) = (operation = 'placement_removed'))");
    }
}
