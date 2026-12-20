<?php

declare(strict_types=1);

namespace App\Board;

use App\Database\Sql;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final class TaskSubtaskStore
{
    public function __construct(private Connection $connection)
    {
    }

    // Serialize topology changes, including archive and permanent deletion, before taking task and project locks.
    public function lockStructure(): void
    {
        if (Sql::isMysql($this->connection)) {
            if (false === $this->connection->fetchOne('SELECT id FROM task_structure_lock WHERE id = 1 FOR UPDATE')) {
                throw new \RuntimeException('The task structure lock is missing.');
            }

            return;
        }
        $this->connection->executeQuery('SELECT pg_advisory_xact_lock(1870111, 6)');
    }

    /** @param list<int> $taskIds */
    public function lockTasks(array $taskIds): void
    {
        if ([] === $taskIds) {
            return;
        }
        $this->connection->fetchFirstColumn(
            'SELECT id FROM task WHERE id IN (?) ORDER BY id'.Sql::writeLock($this->connection),
            [$taskIds], [ArrayParameterType::INTEGER],
        );
    }

    public function lockEditableTasks(array $taskIds, int $accountId): bool
    {
        $scope = array_merge($taskIds, $this->connection->fetchFirstColumn(
            'SELECT parent_id FROM task_subtask WHERE child_id IN (?)',
            [$taskIds], [ArrayParameterType::INTEGER],
        ));
        $this->lockTasks($scope);
        $projects = $this->connection->fetchFirstColumn(<<<'SQL'
            SELECT id FROM project
            WHERE EXISTS (SELECT 1 FROM task_placement p WHERE p.project_id = project.id AND p.task_id IN (?))
            ORDER BY id FOR SHARE
            SQL, [$scope], [ArrayParameterType::INTEGER]);
        if ($projects) {
            $this->connection->fetchFirstColumn(
                'SELECT project_id FROM project_member WHERE project_id IN (?) AND user_id = ? ORDER BY project_id'.(Sql::isMysql($this->connection) ? ' FOR SHARE' : ' FOR KEY SHARE'),
                [$projects, $accountId], [ArrayParameterType::INTEGER],
            );
        }

        // Re-evaluate in a new snapshot after all locks, including a concurrent member removal.
        foreach (array_unique($taskIds) as $taskId) {
            if (null === $this->editableTask($taskId, $accountId)) {
                return false;
            }
        }

        return true;
    }

    public function editableTask(int $taskId, int $accountId): ?array
    {
        return $this->connection->fetchAssociative(TaskVisibility::editable($this->connection).<<<'SQL'
            SELECT task.id, task.name, task.description, task.completed
            FROM editable_task JOIN task ON task.id = editable_task.id
            SQL, TaskVisibility::parameters($taskId, $accountId)) ?: null;
    }

    public function hasParent(int $taskId): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM task_subtask WHERE child_id = ?', [$taskId]);
    }

    public function hasChildren(int $taskId): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM task_subtask WHERE parent_id = ? LIMIT 1', [$taskId]);
    }

    public function isLinked(int $parentId, int $childId): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM task_subtask WHERE parent_id = ? AND child_id = ?', [$parentId, $childId],
        );
    }

    public function add(int $parentId, int $childId): void
    {
        $this->connection->insert('task_subtask', ['parent_id' => $parentId, 'child_id' => $childId]);
    }

    public function remove(int $parentId, int $childId): void
    {
        $this->connection->delete('task_subtask', ['parent_id' => $parentId, 'child_id' => $childId]);
    }

    public function internalChildren(int $taskId): array
    {
        return $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT task.id, task.name
            FROM task_subtask link JOIN task ON task.id = link.child_id
            WHERE link.parent_id = ? AND NOT EXISTS (SELECT 1 FROM task_placement WHERE task_id = link.child_id)
            ORDER BY task.id
            SQL, [$taskId]);
    }

    /** @param list<int> $taskIds */
    public function visibleLinks(array $taskIds, int $accountId): array
    {
        if ([] === $taskIds) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(TaskVisibility::access($this->connection).<<<'SQL'
            ,
            links AS (
                SELECT link.parent_id AS anchor, link.child_id AS related, 'subtasks' AS direction
                FROM task_subtask link WHERE link.parent_id IN (:ids)
                UNION ALL
                SELECT link.child_id, link.parent_id, 'parent'
                FROM task_subtask link WHERE link.child_id IN (:ids)
            )
            SELECT links.anchor, links.direction, task.id, task.name, task.archived_at, task.completed,
                   placement.project_id, placement.project_name, placement.code, placement.project_archived_at,
                   active.task_id IS NULL AS project_read_only,
                   section.id AS section_id, section.name AS section_name, placement.position
            FROM links
            JOIN visible_tasks anchor ON anchor.task_id = links.anchor
            JOIN visible_tasks related ON related.task_id = links.related
            JOIN task ON task.id = links.related
            LEFT JOIN active_visible_tasks active ON active.task_id = task.id
            LEFT JOIN visible_placements placement ON placement.task_id = task.id
            LEFT JOIN board_section section ON section.project_id = placement.project_id AND section.id = placement.section_id
            ORDER BY links.anchor, task.id, placement.project_id
            SQL, ['ids' => $taskIds, 'owner_id' => $accountId, 'member_id' => $accountId],
            ['ids' => ArrayParameterType::INTEGER]);

        $items = [];
        foreach ($rows as $row) {
            $reference = &$items[(int) $row['anchor']][$row['direction']][(int) $row['id']];
            $reference ??= [
                'id' => (int) $row['id'], 'name' => $row['name'], 'placements' => [],
            ] + ($row['completed'] ? ['completed' => true] : [])
                + (null === $row['archived_at'] ? [] : ['archivedAt' => TaskArchiveStore::archiveDate($row['archived_at'])])
                + ($row['project_read_only'] ? ['readOnly' => true] : []);
            if (null !== $row['project_id']) {
                $reference['placements'][] = TaskLookup::placement($row, (int) $row['id']);
            }
            unset($reference);
        }

        $result = [];
        foreach ($items as $taskId => $directions) {
            if (isset($directions['parent'])) {
                $result[$taskId]['parent'] = reset($directions['parent']);
            }
            if (isset($directions['subtasks'])) {
                $result[$taskId]['subtasks'] = array_values($directions['subtasks']);
            }
        }

        return $result;
    }

    public function candidates(int $parentId, int $accountId, string $query): array
    {
        $matches = match (true) {
            1 === preg_match('/\A[0-9]+\z/', $query) => 'CONCAT(target.id) = :query',
            1 === preg_match('/\A[A-Za-z][A-Za-z0-9]*-[0-9]+\z/', $query) => "LOWER(CONCAT(placement.code, '-', target.id)) = LOWER(:query)",
            default => 'POSITION(LOWER(:query) IN LOWER(target.name)) > 0',
        };
        $matchesEarlier = str_replace('placement.', 'earlier.', $matches);

        return $this->connection->fetchAllAssociative(TaskVisibility::forTask($this->connection).<<<SQL
            SELECT task.id, task.name, candidate.project_id, candidate.project_name, candidate.code,
                   section.id AS section_id, section.name AS section_name, candidate.position
            FROM active_visible_task
            JOIN task parent ON parent.id = active_visible_task.task_id AND parent.archived_at IS NULL
            CROSS JOIN LATERAL (
                SELECT placement.*
                FROM visible_placements placement
                JOIN task target ON target.id = placement.task_id AND target.archived_at IS NULL
                WHERE placement.task_id <> active_visible_task.task_id
                  AND placement.project_archived_at IS NULL
                  AND NOT EXISTS (SELECT 1 FROM task_subtask link WHERE link.child_id = parent.id)
                  AND NOT EXISTS (SELECT 1 FROM task_subtask link WHERE link.child_id = target.id OR link.parent_id = target.id)
                  AND $matches
                  AND NOT EXISTS (
                      SELECT 1 FROM visible_placements earlier
                      WHERE earlier.task_id = placement.task_id AND earlier.project_id < placement.project_id
                        AND earlier.project_archived_at IS NULL
                        AND $matchesEarlier
                  )
                ORDER BY placement.task_id, placement.project_id
                LIMIT 30
            ) candidate
            JOIN task ON task.id = candidate.task_id
            JOIN board_section section ON section.project_id = candidate.project_id AND section.id = candidate.section_id
            ORDER BY task.id
            SQL, TaskVisibility::parameters($parentId, $accountId) + ['query' => $query]);
    }
}
