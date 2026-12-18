<?php

declare(strict_types=1);

namespace App\Board;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final class TaskCompletionStore
{
    public function __construct(private Connection $connection)
    {
    }

    public function completed(int $id): bool
    {
        return (bool) $this->connection->fetchOne('SELECT completed FROM task WHERE id = ?', [$id]);
    }

    /** Null means no blocker exists. Return only references visible to this account. */
    public function blockers(int $id, int $account): ?array
    {
        $rows = $this->connection->fetchAllAssociative(TaskVisibility::access($this->connection).<<<'SQL'
            , blockers AS (
                SELECT first_task_id AS id FROM task_relation WHERE second_task_id = :task AND kind = 'blocks'
                UNION ALL
                SELECT second_task_id FROM task_relation WHERE first_task_id = :task AND kind = 'waits_for'
            )
            SELECT visible.task_id, CASE WHEN visible.task_id IS NOT NULL THEN task.name END AS name, placement.code
            FROM blockers
            JOIN task ON task.id = blockers.id AND NOT task.completed AND task.archived_at IS NULL
            LEFT JOIN visible_tasks visible ON visible.task_id = task.id
            LEFT JOIN LATERAL (
                SELECT code FROM visible_placements
                WHERE task_id = visible.task_id AND code IS NOT NULL ORDER BY project_id LIMIT 1
            ) placement ON TRUE
            ORDER BY visible.task_id
            SQL, ['task' => $id, 'owner_id' => $account, 'member_id' => $account]);
        if ([] === $rows) {
            return null;
        }
        $visible = [];
        foreach ($rows as $row) {
            if (null !== $row['task_id']) {
                $visible[] = ['id' => (int) $row['task_id'], 'name' => $row['name']]
                    + (null === $row['code'] ? [] : ['key' => $row['code'].'-'.$row['task_id']]);
            }
        }

        return $visible;
    }

    public function update(int $id, bool $completed): void
    {
        $this->connection->update('task', ['completed' => $completed], ['id' => $id], ['completed' => ParameterType::BOOLEAN]);
    }
}

