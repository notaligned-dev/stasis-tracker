<?php

declare(strict_types=1);

namespace DoctrineMigrationsMysql;

use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218000000 extends AbstractMigration
{
    private const TABLE_OPTIONS = ' ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_0900_bin';

    public function getDescription(): string
    {
        return 'Install the Stasis Tracker schema on an empty MySQL 8.4 database';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof MySQLPlatform, 'This migration requires MySQL.');
        $existing = $this->connection->fetchOne(
            "SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name <> 'doctrine_migration_versions' LIMIT 1",
        );
        $this->abortIf(false !== $existing, 'The MySQL baseline requires an empty database.');

        $this->addSql(<<<'SQL'
            CREATE TABLE app_user (
                id INT AUTO_INCREMENT PRIMARY KEY,
                login VARCHAR(64) NOT NULL,
                password VARCHAR(255) NOT NULL,
                api_token_hash VARCHAR(64),
                email VARCHAR(254),
                password_changed_us BIGINT,
                UNIQUE KEY uniq_app_user_login (login),
                UNIQUE KEY uniq_app_user_api_token_hash (api_token_hash),
                UNIQUE KEY uniq_app_user_email (email)
            )
            SQL.self::TABLE_OPTIONS);

        $this->addSql(<<<'SQL'
            CREATE TABLE project_section (
                id INT AUTO_INCREMENT PRIMARY KEY,
                owner_id INT NOT NULL,
                name VARCHAR(255) NOT NULL,
                UNIQUE KEY uniq_project_section_owner_name (owner_id, (LOWER(name))),
                FOREIGN KEY (owner_id) REFERENCES app_user (id) ON DELETE CASCADE
            )
            SQL.self::TABLE_OPTIONS);

        $this->addSql(<<<'SQL'
            CREATE TABLE project (
                id INT AUTO_INCREMENT PRIMARY KEY,
                owner_id INT NOT NULL,
                name VARCHAR(255) NOT NULL,
                description LONGTEXT NOT NULL,
                code VARCHAR(8),
                project_section_id INT,
                UNIQUE KEY uniq_project_code (code),
                FOREIGN KEY (owner_id) REFERENCES app_user (id),
                FOREIGN KEY (project_section_id) REFERENCES project_section (id) ON DELETE SET NULL,
                CHECK (REGEXP_LIKE(code, '^[A-Z]', 'c') AND NOT REGEXP_LIKE(code, '[^A-Z0-9]', 'c'))
            )
            SQL.self::TABLE_OPTIONS);

        $this->addSql(<<<'SQL'
            CREATE TABLE project_member (
                project_id INT NOT NULL,
                user_id INT NOT NULL,
                PRIMARY KEY (project_id, user_id),
                FOREIGN KEY (project_id) REFERENCES project (id) ON DELETE CASCADE,
                FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE
            )
            SQL.self::TABLE_OPTIONS);

        $this->addSql(<<<'SQL'
            CREATE TABLE board_section (
                id INT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                name VARCHAR(255) NOT NULL,
                position INT NOT NULL CHECK (position >= 0),
                UNIQUE (project_id, id),
                UNIQUE (project_id, position),
                FOREIGN KEY (project_id) REFERENCES project (id) ON DELETE CASCADE
            )
            SQL.self::TABLE_OPTIONS);

        $this->addSql(<<<'SQL'
            CREATE TABLE task (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(255) NOT NULL,
                description LONGTEXT NOT NULL,
                deadline DATE,
                archived_at DATETIME(6),
                completed BOOLEAN NOT NULL DEFAULT FALSE CHECK (completed IN (0, 1))
            )
            SQL.self::TABLE_OPTIONS);

        $this->addSql(<<<'SQL'
            CREATE TABLE task_placement (
                project_id INT NOT NULL,
                task_id INT NOT NULL,
                section_id INT NOT NULL,
                position BIGINT NOT NULL CHECK (position >= 0),
                PRIMARY KEY (project_id, task_id),
                UNIQUE (section_id, position),
                FOREIGN KEY (task_id) REFERENCES task (id) ON DELETE CASCADE,
                FOREIGN KEY (project_id, section_id) REFERENCES board_section (project_id, id) ON DELETE CASCADE
            )
            SQL.self::TABLE_OPTIONS);

        $this->addSql(<<<'SQL'
            CREATE TABLE task_comment (
                id INT AUTO_INCREMENT PRIMARY KEY,
                task_id INT NOT NULL,
                author_id INT NOT NULL,
                created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
                text LONGTEXT NOT NULL CHECK (REGEXP_LIKE(text, '[^[:space:]]')),
                source VARCHAR(3) NOT NULL CHECK (source IN ('web', 'api', 'ai')),
                KEY idx_task_comment_timeline (task_id, created_at, id),
                FOREIGN KEY (task_id) REFERENCES task (id) ON DELETE CASCADE,
                FOREIGN KEY (author_id) REFERENCES app_user (id)
            )
            SQL.self::TABLE_OPTIONS);

        $this->addSql(<<<'SQL'
            CREATE TABLE task_history (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                task_id INT NOT NULL,
                author_id INT NOT NULL,
                created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
                operation VARCHAR(20) NOT NULL,
                project_id INT,
                related_task_id INT,
                old_values JSON,
                new_values JSON,
                KEY idx_task_history_timeline (task_id, id),
                CONSTRAINT task_history_operation_check CHECK (operation IN (
                    'created', 'updated', 'moved', 'placement_added', 'placement_removed', 'archived', 'restored',
                    'subtask_created', 'subtask_linked', 'subtask_unlinked', 'relation_added', 'relation_removed', 'completion_changed'
                )),
                CONSTRAINT task_history_project_check CHECK ((project_id IS NULL) = (operation IN (
                    'updated', 'archived', 'restored', 'subtask_created', 'subtask_linked', 'subtask_unlinked',
                    'relation_added', 'relation_removed', 'completion_changed'
                ))),
                CONSTRAINT task_history_old_values_check CHECK ((old_values IS NULL) = (operation IN (
                    'created', 'placement_added', 'archived', 'restored',
                    'subtask_created', 'subtask_linked', 'subtask_unlinked', 'relation_added'
                ))),
                CONSTRAINT task_history_new_values_check CHECK ((new_values IS NULL) = (operation IN (
                    'placement_removed', 'archived', 'restored', 'subtask_linked', 'subtask_unlinked', 'relation_removed'
                ))),
                CONSTRAINT task_history_relation_target_check CHECK (
                    operation NOT IN ('relation_added', 'relation_removed') OR related_task_id IS NOT NULL
                )
            )
            SQL.self::TABLE_OPTIONS);

        $this->addSql(<<<'SQL'
            CREATE TABLE project_task_field (
                id INT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                name VARCHAR(255) NOT NULL,
                type VARCHAR(8) NOT NULL CHECK (type IN ('text', 'date', 'number', 'member', 'choice', 'duration')),
                options JSON NOT NULL DEFAULT (JSON_ARRAY()),
                KEY idx_project_task_field_project (project_id, id),
                FOREIGN KEY (project_id) REFERENCES project (id) ON DELETE CASCADE
            )
            SQL.self::TABLE_OPTIONS);

        $this->addSql(<<<'SQL'
            CREATE TABLE task_field_value (
                task_id INT NOT NULL,
                field_id INT NOT NULL,
                value LONGTEXT,
                PRIMARY KEY (task_id, field_id),
                FOREIGN KEY (task_id) REFERENCES task (id) ON DELETE CASCADE,
                FOREIGN KEY (field_id) REFERENCES project_task_field (id) ON DELETE CASCADE
            )
            SQL.self::TABLE_OPTIONS);

        $this->addSql(<<<'SQL'
            CREATE TABLE project_view_field_display (
                project_id INT NOT NULL,
                account_id INT NOT NULL,
                view_kind VARCHAR(5) NOT NULL CHECK (view_kind IN ('board', 'list')),
                field_keys JSON NOT NULL CHECK (JSON_TYPE(field_keys) = 'ARRAY'),
                PRIMARY KEY (account_id, project_id, view_kind),
                FOREIGN KEY (project_id) REFERENCES project (id) ON DELETE CASCADE,
                FOREIGN KEY (account_id) REFERENCES app_user (id) ON DELETE CASCADE
            )
            SQL.self::TABLE_OPTIONS);

        $this->addSql(<<<'SQL'
            CREATE TABLE project_saved_view (
                id INT AUTO_INCREMENT PRIMARY KEY,
                project_id INT NOT NULL,
                author_id INT NOT NULL,
                name VARCHAR(100) NOT NULL,
                shared BOOLEAN NOT NULL DEFAULT FALSE CHECK (shared IN (0, 1)),
                config JSON NOT NULL CHECK (JSON_TYPE(config) = 'OBJECT'),
                UNIQUE (project_id, author_id, name),
                FOREIGN KEY (project_id) REFERENCES project (id) ON DELETE CASCADE,
                FOREIGN KEY (author_id) REFERENCES app_user (id) ON DELETE CASCADE
            )
            SQL.self::TABLE_OPTIONS);

        // InnoDB permits checks on virtual columns derived from cascading foreign keys.
        $this->addSql(<<<'SQL'
            CREATE TABLE account_link (
                token_hash VARCHAR(64) PRIMARY KEY,
                purpose VARCHAR(8) NOT NULL,
                user_id INT,
                email VARCHAR(254),
                expires_at DATETIME(6) NOT NULL,
                valid_recipient BOOLEAN AS (
                    (purpose = 'invite' AND email IS NOT NULL AND user_id IS NULL)
                    OR (purpose = 'reset' AND user_id IS NOT NULL AND email IS NULL)
                ) VIRTUAL,
                CHECK (valid_recipient = 1),
                KEY account_link_expires_idx (expires_at),
                FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE
            )
            SQL.self::TABLE_OPTIONS);

        $this->addSql(<<<'SQL'
            CREATE TABLE account_recovery_job (
                email VARCHAR(254) PRIMARY KEY,
                requested_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
                KEY account_recovery_job_requested_idx (requested_at, email)
            )
            SQL.self::TABLE_OPTIONS);

        $this->addSql(<<<'SQL'
            CREATE TABLE account_recovery_rate (
                bucket BIGINT NOT NULL,
                key_hash VARCHAR(64) NOT NULL,
                attempts SMALLINT NOT NULL,
                PRIMARY KEY (bucket, key_hash)
            )
            SQL.self::TABLE_OPTIONS);

        $this->addSql(<<<'SQL'
            CREATE TABLE task_subtask (
                child_id INT PRIMARY KEY,
                parent_id INT NOT NULL,
                different_tasks BOOLEAN AS (child_id <> parent_id) VIRTUAL,
                CHECK (different_tasks = 1),
                KEY task_subtask_parent_idx (parent_id, child_id),
                FOREIGN KEY (child_id) REFERENCES task (id) ON DELETE CASCADE,
                FOREIGN KEY (parent_id) REFERENCES task (id) ON DELETE CASCADE
            )
            SQL.self::TABLE_OPTIONS);

        $this->addSql(<<<'SQL'
            CREATE TABLE task_relation (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                first_task_id INT NOT NULL,
                second_task_id INT NOT NULL,
                kind VARCHAR(9) NOT NULL CHECK (kind IN ('blocks', 'waits_for', 'related')),
                ordered_tasks BOOLEAN AS (first_task_id < second_task_id) VIRTUAL,
                CHECK (ordered_tasks = 1),
                UNIQUE (first_task_id, second_task_id),
                KEY task_relation_second_idx (second_task_id, first_task_id),
                FOREIGN KEY (first_task_id) REFERENCES task (id) ON DELETE CASCADE,
                FOREIGN KEY (second_task_id) REFERENCES task (id) ON DELETE CASCADE
            )
            SQL.self::TABLE_OPTIONS);

        $this->addSql(<<<'SQL'
            CREATE TABLE task_structure_lock (
                id INT PRIMARY KEY CHECK (id = 1)
            )
            SQL.self::TABLE_OPTIONS);
        $this->addSql('INSERT INTO task_structure_lock (id) VALUES (1)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof MySQLPlatform, 'This migration requires MySQL.');
        foreach (['app_user', 'task', 'account_recovery_job', 'account_recovery_rate'] as $table) {
            $this->abortIf(false !== $this->connection->fetchOne('SELECT 1 FROM '.$table.' LIMIT 1'),
                'The MySQL baseline can only be removed from an empty installation. Restore a backup to roll back a populated database.');
        }

        $this->addSql('DROP TABLE task_structure_lock, task_relation, task_subtask, account_recovery_rate, account_recovery_job, account_link, project_saved_view, project_view_field_display');
        $this->addSql('DROP TABLE task_field_value, project_task_field, task_history, task_comment, task_placement, task, board_section, project_member, project, project_section, app_user');
    }
}
