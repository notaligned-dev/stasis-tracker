<?php

declare(strict_types=1);

namespace App\Board;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final class TaskRelationStore
{
    private const REFERENCES = <<<'SQL'
        SELECT matches.relation_id, matches.kind, matches.first_task_id,
               task.id, task.name, task.archived_at,
               placement.project_id, placement.project_name, placement.code,
               section.id AS section_id, section.name AS section_name, placement.position
        FROM visible_task
        LEFT JOIN matches ON TRUE
        LEFT JOIN task ON task.id = matches.target_id
        LEFT JOIN visible_placements placement ON placement.task_id = task.id
        LEFT JOIN board_section section ON section.project_id = placement.project_id AND section.id = placement.section_id
        ORDER BY matches.exact_reference DESC NULLS LAST, task.id, placement.project_id
        SQL;

    public function __construct(private Connection $db, private TaskSubtaskStore $subtasks)
    {
    }

    public function list(int $taskId, int $accountId): ?array
    {
        $rows = $this->db->fetchAllAssociative(TaskVisibility::CTE.<<<'SQL'
            , incident AS (
                SELECT id AS relation_id, kind, first_task_id, second_task_id AS target_id
                FROM task_relation WHERE first_task_id = :task_id
                UNION ALL
                SELECT id, kind, first_task_id, first_task_id
                FROM task_relation WHERE second_task_id = :task_id
            ), matches AS (
                SELECT incident.*, FALSE AS exact_reference FROM incident
                JOIN visible_tasks target ON target.task_id = incident.target_id
            )
            SQL."\n".self::REFERENCES, TaskVisibility::parameters($taskId, $accountId));
        if ([] === $rows) {
            return null;
        }
        $refs = $this->references($rows);
        $items = [];
        foreach ($rows as $row) {
            if (null === $row['relation_id']) {
                continue;
            }
            $id = (string) $row['relation_id'];
            $type = TaskRelationType::from($row['kind']);
            $items[$id] = [
                'id' => $id,
                'type' => ((int) $row['first_task_id'] === $taskId ? $type : $type->reverse())->value,
                'task' => $refs[(int) $row['id']],
            ];
        }

        return array_values($items);
    }

    public function candidates(int $taskId, int $accountId, string $query, string $numericReference): ?array
    {
        $rows = $this->db->fetchAllAssociative(TaskVisibility::CTE.<<<'SQL'
            , matches AS (
                SELECT target.id AS target_id, NULL AS relation_id, NULL AS kind, NULL AS first_task_id,
                       reference_match.exact_reference
                FROM visible_task
                JOIN task anchor ON anchor.id = visible_task.task_id AND anchor.archived_at IS NULL
                JOIN visible_tasks allowed ON allowed.task_id <> anchor.id
                JOIN task target ON target.id = allowed.task_id AND target.archived_at IS NULL
                CROSS JOIN LATERAL (
                    SELECT target.id::text = :numeric_reference OR EXISTS (
                        SELECT 1 FROM visible_placements placement WHERE placement.task_id = target.id
                          AND lower(placement.code || '-' || target.id) = lower(:query)
                    ) AS exact_reference
                ) reference_match
                WHERE :query <> ''
                  AND (reference_match.exact_reference OR strpos(lower(target.name), lower(:query)) > 0)
                AND NOT EXISTS (
                    SELECT 1 FROM task_relation link
                    WHERE link.first_task_id = LEAST(anchor.id, target.id)
                      AND link.second_task_id = GREATEST(anchor.id, target.id)
                )
                ORDER BY reference_match.exact_reference DESC, target.id
                LIMIT 30
            )
            SQL."\n".self::REFERENCES, TaskVisibility::parameters($taskId, $accountId) + [
                'query' => $query,
                'numeric_reference' => $numericReference,
            ]);

        return [] === $rows ? null : array_values($this->references($rows));
    }

    // Share SA-6's lock with first placements, archive and deletion. It also serializes graph writes.
    public function lockStructure(): void
    {
        $this->subtasks->lockStructure();
    }

    public function lockEditablePair(int $taskId, int $targetId, int $accountId): bool
    {
        $scope = array_merge([$taskId, $targetId], $this->db->fetchFirstColumn(
            'SELECT parent_id FROM task_subtask WHERE child_id IN (?)',
            [[$taskId, $targetId]], [ArrayParameterType::INTEGER],
        ));
        $this->subtasks->lockTasks($scope);
        $projects = $this->db->fetchFirstColumn(<<<'SQL'
            SELECT id FROM project
            WHERE EXISTS (SELECT 1 FROM task_placement p WHERE p.project_id = project.id AND p.task_id IN (?))
            ORDER BY id FOR SHARE
            SQL, [$scope], [ArrayParameterType::INTEGER]);
        if ($projects) {
            $this->db->fetchFirstColumn(
                'SELECT project_id FROM project_member WHERE project_id IN (?) AND user_id = ? ORDER BY project_id FOR KEY SHARE',
                [$projects, $accountId], [ArrayParameterType::INTEGER],
            );
        }

        // Re-evaluate in a new snapshot after all locks, including a concurrent member removal.
        return $this->subtasks->editableTask($taskId, $accountId) !== null
            && ($taskId === $targetId || $this->subtasks->editableTask($targetId, $accountId) !== null);
    }

    public function wouldCycle(int $blocker, int $blocked): bool
    {
        return false !== $this->db->fetchOne(<<<'SQL'
            WITH RECURSIVE dependencies AS NOT MATERIALIZED (
                SELECT first_task_id AS source, second_task_id AS target FROM task_relation WHERE kind = 'blocks'
                UNION ALL
                SELECT second_task_id, first_task_id FROM task_relation WHERE kind = 'waits_for'
            ), reachable(task_id) AS (
                SELECT CAST(:blocked AS int)
                UNION
                SELECT dependencies.target FROM dependencies JOIN reachable ON dependencies.source = reachable.task_id
            )
            SELECT 1 FROM reachable WHERE task_id = :blocker
            SQL, ['blocker' => $blocker, 'blocked' => $blocked]);
    }

    public function add(int $taskId, int $targetId, TaskRelationType $type): ?string
    {
        $id = $this->db->fetchOne(<<<'SQL'
            INSERT INTO task_relation (first_task_id, second_task_id, kind) VALUES (?, ?, ?)
            ON CONFLICT (first_task_id, second_task_id) DO NOTHING RETURNING id
            SQL, [min($taskId, $targetId), max($taskId, $targetId), ($taskId < $targetId ? $type : $type->reverse())->value]);

        return false === $id ? null : (string) $id;
    }

    /** @return array{taskId: int, type: TaskRelationType}|null */
    public function otherEnd(int $taskId, string $id): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT first_task_id, second_task_id, kind FROM task_relation WHERE id = ? AND ? IN (first_task_id, second_task_id)',
            [$id, $taskId],
        );
        if (false === $row) {
            return null;
        }
        $type = TaskRelationType::from($row['kind']);
        return (int) $row['first_task_id'] === $taskId
            ? ['taskId' => (int) $row['second_task_id'], 'type' => $type]
            : ['taskId' => (int) $row['first_task_id'], 'type' => $type->reverse()];
    }

    public function remove(string $id): void
    {
        $this->db->delete('task_relation', ['id' => $id]);
    }

    private function references(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            if (null === $row['id']) {
                continue;
            }
            $id = (int) $row['id'];
            $result[$id] ??= ['id' => $id, 'name' => $row['name'], 'placements' => []]
                + (null === $row['archived_at'] ? [] : ['archivedAt' => TaskArchiveStore::archiveDate($row['archived_at'])]);
            if (null !== $row['project_id']) {
                $result[$id]['placements'][] = TaskLookup::placement($row, $id);
            }
        }

        return $result;
    }
}
