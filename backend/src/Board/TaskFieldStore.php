<?php

declare(strict_types=1);

namespace App\Board;

use App\Project\ProjectTaskFields;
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
        $rows = $this->connection->fetchAllAssociative(TaskVisibility::ACCESS.<<<'SQL'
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
            SELECT selected.id AS task_id, selected.deadline, field.id, field.name, field.type, value.value
            FROM selected
            LEFT JOIN applicable ON applicable.task_id = selected.id
            LEFT JOIN project_task_field field ON field.id = applicable.field_id
            LEFT JOIN task_field_value value ON value.task_id = selected.id AND value.field_id = field.id
            ORDER BY selected.id, field.id
            SQL, ['task_ids' => $taskIds, 'owner_id' => $accountId, 'member_id' => $accountId],
            ['task_ids' => ArrayParameterType::INTEGER]);

        $fields = [];
        foreach ($rows as $row) {
            $taskId = (int) $row['task_id'];
            $fields[$taskId] ??= [self::DEADLINE_DEFINITION + ['value' => $row['deadline']]];
            if (null !== $row['id']) {
                $fields[$taskId][] = ProjectTaskFields::definition($row) + ['value' => $row['value']];
            }
        }

        return $fields;
    }

    public function write(int $taskId, string $key, ?string $value): void
    {
        if (self::DEADLINE === $key) {
            $this->connection->update('task', ['deadline' => $value], ['id' => $taskId]);

            return;
        }
        $fieldId = (int) substr($key, strlen('field_'));
        $this->connection->executeStatement(
            'INSERT INTO task_field_value (task_id, field_id, value) VALUES (?, ?, ?)
             ON CONFLICT (task_id, field_id) DO UPDATE SET value = EXCLUDED.value',
            [$taskId, $fieldId, $value],
        );
    }
}
