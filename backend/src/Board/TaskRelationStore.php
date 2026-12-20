<?php

declare(strict_types=1);

namespace App\Board;

use App\Database\Sql;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final class TaskRelationStore
{
    private const REFERENCES = <<<'SQL'
        SELECT matches.relation_id, matches.kind, matches.first_task_id,
               task.id, task.name, task.archived_at, task.completed,
               placement.project_id, placement.project_name, placement.code, placement.project_archived_at,
               active.task_id IS NULL AS project_read_only,
               section.id AS section_id, section.name AS section_name, placement.position
        FROM visible_task
        LEFT JOIN matches ON TRUE
        LEFT JOIN task ON task.id = matches.target_id
        LEFT JOIN active_visible_tasks active ON active.task_id = task.id
        LEFT JOIN visible_placements placement ON placement.task_id = task.id
        LEFT JOIN board_section section ON section.project_id = placement.project_id AND section.id = placement.section_id
        ORDER BY matches.exact_reference DESC, task.id, placement.project_id
        SQL;

    public function __construct(private Connection $db, private TaskSubtaskStore $subtasks)
    {
    }

    public function list(int $taskId, int $accountId): ?array
    {
        $rows = $this->db->fetchAllAssociative(TaskVisibility::forTask($this->db).<<<'SQL'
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
        $rows = $this->db->fetchAllAssociative(TaskVisibility::forTask($this->db).<<<'SQL'
            , matches AS (
                SELECT target.id AS target_id, NULL AS relation_id, NULL AS kind, NULL AS first_task_id,
                       reference_match.exact_reference
                FROM active_visible_task
                JOIN task anchor ON anchor.id = active_visible_task.task_id AND anchor.archived_at IS NULL
                JOIN active_visible_tasks allowed ON allowed.task_id <> anchor.id
                JOIN task target ON target.id = allowed.task_id AND target.archived_at IS NULL
                CROSS JOIN LATERAL (
                    SELECT CONCAT(target.id) = :numeric_reference OR EXISTS (
                        SELECT 1 FROM visible_placements placement WHERE placement.task_id = target.id
                          AND placement.code IS NOT NULL
                          AND lower(CONCAT(placement.code, '-', target.id)) = lower(:query)
                    ) AS exact_reference
                ) reference_match
                WHERE :query <> ''
                  AND (reference_match.exact_reference OR POSITION(LOWER(:query) IN LOWER(target.name)) > 0)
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
        return $this->subtasks->lockEditableTasks([$taskId, $targetId], $accountId);
    }

    public function wouldCycle(int $blocker, int $blocked): bool
    {
        $mysql = Sql::isMysql($this->db);
        $hint = $mysql ? '' : 'NOT MATERIALIZED ';
        $recursionHint = $mysql ? '/*+ SET_VAR(cte_max_recursion_depth = 4294967295) */' : '';

        return false !== $this->db->fetchOne(<<<SQL
            WITH RECURSIVE dependencies AS {$hint}(
                SELECT first_task_id AS source, second_task_id AS target FROM task_relation WHERE kind = 'blocks'
                UNION ALL
                SELECT second_task_id, first_task_id FROM task_relation WHERE kind = 'waits_for'
            ), reachable(task_id) AS (
                SELECT id FROM task WHERE id = :blocked
                UNION
                SELECT dependencies.target FROM dependencies JOIN reachable ON dependencies.source = reachable.task_id
            )
            SELECT $recursionHint 1 FROM reachable WHERE task_id = :blocker
            SQL, ['blocker' => $blocker, 'blocked' => $blocked]);
    }

    public function add(int $taskId, int $targetId, TaskRelationType $type): ?string
    {
        $sql = 'INSERT INTO task_relation (first_task_id, second_task_id, kind) VALUES (?, ?, ?)';
        if (!Sql::isMysql($this->db)) {
            $sql .= ' ON CONFLICT (first_task_id, second_task_id) DO NOTHING';
        }
        try {
            $id = Sql::insertId($this->db, $sql, [
                min($taskId, $targetId),
                max($taskId, $targetId),
                ($taskId < $targetId ? $type : $type->reverse())->value,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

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
                + ($row['completed'] ? ['completed' => true] : [])
                + (null === $row['archived_at'] ? [] : ['archivedAt' => TaskArchiveStore::archiveDate($row['archived_at'])])
                + ($row['project_read_only'] ? ['readOnly' => true] : []);
            if (null !== $row['project_id']) {
                $result[$id]['placements'][] = TaskLookup::placement($row, $id);
            }
        }

        return $result;
    }
}
