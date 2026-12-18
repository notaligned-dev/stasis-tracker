<?php

declare(strict_types=1);

namespace App\Board;

use App\Project\ProjectTaskFields;
use App\Database\Sql;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final class TaskFieldStore
{
    public const DEADLINE = 'deadline';
    public const DEADLINE_DEFINITION = ['key' => self::DEADLINE, 'name' => 'Срок', 'type' => 'date'];

    public function __construct(private Connection $connection)
    {
    }

    /** @param list<int> $taskIds */
    public function read(array $taskIds, int $accountId): array
    {
        if ([] === $taskIds) {
            return [];
        }
        // Access is checked for the task. Its fields come from all its placements
        // and from previously filled fields that stay attached after removal.
        $integer = Sql::isMysql($this->connection) ? 'SIGNED' : 'int';
        $rows = $this->connection->fetchAllAssociative(TaskVisibility::access($this->connection).<<<SQL
            ,
            selected AS (
                SELECT task.id, task.deadline
                FROM task
                JOIN visible_tasks visible ON visible.task_id = task.id
                WHERE task.id IN (:task_ids)
            ),
            applicable AS (
                SELECT p.task_id, field.id AS field_id
                FROM selected
                JOIN task_placement p ON p.task_id = selected.id
                JOIN project_task_field field ON field.project_id = p.project_id
                UNION
                SELECT value.task_id, value.field_id
                FROM selected
                JOIN task_field_value value ON value.task_id = selected.id
            )
            SELECT selected.id AS task_id, selected.deadline, field.id, field.name, field.type, field.options,
                   visible_project.id AS visible_project_id, assigned.login AS assigned_login,
                   (assigned.id = project.owner_id OR assignment.user_id IS NOT NULL) AS assigned_in_project,
                   CASE WHEN field.type <> 'member' OR visible_project.id IS NOT NULL THEN value.value END AS value
            FROM selected
            LEFT JOIN applicable ON applicable.task_id = selected.id
            LEFT JOIN project_task_field field ON field.id = applicable.field_id
            LEFT JOIN task_field_value value ON value.task_id = selected.id AND value.field_id = field.id
            LEFT JOIN visible_projects visible_project ON field.type = 'member' AND visible_project.id = field.project_id
            LEFT JOIN project ON project.id = visible_project.id
            LEFT JOIN app_user assigned ON assigned.id = CASE WHEN visible_project.id IS NOT NULL THEN CAST(value.value AS $integer) END
            LEFT JOIN project_member assignment ON assignment.project_id = project.id AND assignment.user_id = assigned.id
            ORDER BY selected.id, field.id
            SQL, ['task_ids' => $taskIds, 'owner_id' => $accountId, 'member_id' => $accountId],
            ['task_ids' => ArrayParameterType::INTEGER]);

        $fields = [];
        foreach ($rows as $row) {
            $taskId = (int) $row['task_id'];
            $fields[$taskId] ??= [self::DEADLINE_DEFINITION + ['value' => $row['deadline']]];
            if (null !== $row['id']) {
                $field = ProjectTaskFields::definition($row) + ['value' => $row['value']];
                if ('member' === $row['type']) {
                    $field += null === $row['visible_project_id']
                        ? ['unavailable' => true]
                        : ['projectId' => (int) $row['visible_project_id']];
                    if (null !== $row['value']) {
                        $field += ['label' => $row['assigned_login'], 'formerMember' => !$row['assigned_in_project']];
                    }
                }
                if ('choice' === $row['type'] && null !== $row['value']) {
                    $option = array_column($field['options'], null, 'id')[$row['value']] ?? null;
                    $field += ['label' => $option['label'] ?? null];
                }
                $fields[$taskId][] = $field;
            }
        }

        return $fields;
    }

    public function lockDefinition(string $key): void
    {
        if (null !== $id = ProjectTaskFields::fieldId($key)) {
            $this->connection->fetchOne('SELECT id FROM project_task_field WHERE id = ? FOR SHARE', [$id]);
        }
    }

    public function lockMember(int $projectId, int $accountId): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT id FROM project WHERE id = ? AND owner_id = ? FOR SHARE', [$projectId, $accountId],
        ) || false !== $this->connection->fetchOne(
            'SELECT user_id FROM project_member WHERE project_id = ? AND user_id = ? FOR SHARE', [$projectId, $accountId],
        );
    }

    public function write(int $taskId, string $key, ?string $value): void
    {
        if (self::DEADLINE === $key) {
            $this->connection->update('task', ['deadline' => $value], ['id' => $taskId]);

            return;
        }
        $fieldId = (int) substr($key, strlen('field_'));
        $upsert = Sql::isMysql($this->connection)
            ? ' AS incoming ON DUPLICATE KEY UPDATE value = incoming.value'
            : ' ON CONFLICT (task_id, field_id) DO UPDATE SET value = EXCLUDED.value';
        $this->connection->executeStatement(
            'INSERT INTO task_field_value (task_id, field_id, value) VALUES (?, ?, ?)'.$upsert,
            [$taskId, $fieldId, $value],
        );
    }
}
