<?php

namespace App\Board;

use App\Database\Sql;
use App\Project\ProjectWriteLock;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final class Boards
{
    private const DEFAULT_SECTIONS = ['К работе', 'В работе', 'Готово'];
    private const NEXT_POSITION = 'SELECT COALESCE(MAX(position) + 1, 0) FROM task_placement WHERE section_id = :section_id';

    public function __construct(private Connection $connection, private TaskHistory $history)
    {
    }

    public function initialize(int $projectId): void
    {
        foreach (self::DEFAULT_SECTIONS as $position => $name) {
            $this->connection->insert('board_section', ['project_id' => $projectId, 'name' => $name, 'position' => $position]);
        }
    }

    public function read(int $projectId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT section.id AS section_id, section.name AS section_name, task.id, task.name, task.description, task.completed, placement.position
             FROM board_section AS section
             LEFT JOIN task_placement AS placement ON placement.project_id = section.project_id AND placement.section_id = section.id
             LEFT JOIN task ON task.id = placement.task_id AND task.archived_at IS NULL
             WHERE section.project_id = ?
             ORDER BY section.position, placement.position',
            [$projectId],
        );
        $sections = [];
        foreach ($rows as $row) {
            $sectionId = (int) $row['section_id'];
            $sections[$sectionId] ??= ['id' => $sectionId, 'name' => $row['section_name'], 'tasks' => []];
            if (null !== $row['id']) {
                $sections[$sectionId]['tasks'][] = $this->taskData($row);
            }
        }

        return ['projectId' => $projectId, 'sections' => array_values($sections)];
    }

    public function findTaskPlacements(int $taskId, int $accountId): array
    {
        return $this->connection->fetchAllAssociative(
            TaskVisibility::forTask($this->connection).<<<'SQL'
             SELECT task.name, task.description, task.archived_at, task.completed, placement.project_id, placement.project_name,
                    placement.code, placement.project_archived_at, section.id AS section_id, section.name AS section_name, placement.position,
                    NOT EXISTS (SELECT 1 FROM active_visible_task) AS project_read_only,
                    CASE WHEN task.archived_at IS NOT NULL AND placement.project_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM task_placement other
                        JOIN project board ON board.id = other.project_id
                        WHERE other.task_id = task.id AND (board.owner_id <> :owner_id OR board.archived_at IS NOT NULL)
                    ) THEN COALESCE((
                        SELECT MAX(event.id) FROM task_history event
                        WHERE event.task_id = task.id AND event.operation = 'archived'
                    ), 0) END AS deletion_archive_event
             FROM visible_task
             JOIN task ON task.id = visible_task.task_id
             LEFT JOIN visible_placements placement ON placement.task_id = task.id
             LEFT JOIN board_section section ON section.project_id = placement.project_id AND section.id = placement.section_id
             ORDER BY placement.project_id
             SQL, TaskVisibility::parameters($taskId, $accountId),
        );
    }

    public function createSection(int $projectId, string $name): ?array
    {
        return $this->connection->transactional(function () use ($projectId, $name): ?array {
            if (!$this->lockBoard($projectId)) {
                return null;
            }
            $id = Sql::insertId($this->connection,
                'INSERT INTO board_section (project_id, name, position)
                 SELECT ?, ?, COALESCE(MAX(position) + 1, 0) FROM board_section WHERE project_id = ?',
                [$projectId, $name, $projectId],
            );

            return ['id' => (int) $id, 'name' => $name];
        });
    }

    public function renameSection(int $projectId, int $sectionId, string $name): ?array
    {
        return $this->connection->transactional(function () use ($projectId, $sectionId, $name): ?array {
            if (!$this->lockBoard($projectId)) {
                return null;
            }
            $updated = $this->connection->update('board_section', ['name' => $name], ['project_id' => $projectId, 'id' => $sectionId]);

            return $updated ? ['id' => $sectionId, 'name' => $name] : null;
        });
    }

    public function createTask(int $projectId, int $sectionId, string $name, string $description, int $authorId): ?array
    {
        return $this->connection->transactional(function () use ($projectId, $sectionId, $name, $description, $authorId): ?array {
            if (!$this->lockBoard($projectId) || !$this->sectionExists($projectId, $sectionId)) {
                return null;
            }

            $id = (int) Sql::insertId($this->connection,
                'INSERT INTO task (name, description) VALUES (?, ?)',
                [$name, $description],
            );
            $position = $this->appendTask($projectId, $sectionId, $id);
            $task = ['id' => $id, 'name' => $name, 'description' => $description, 'sectionId' => $sectionId, 'position' => $position];
            $this->history->record($id, $authorId, TaskHistoryOperation::Created, $projectId, null, [
                'name' => $name, 'description' => $description, ...$this->placement($task),
            ]);

            return $task;
        });
    }

    /** @return array|'task_not_found'|'section_not_found'|'placement_exists' */
    public function placeTask(int $projectId, int $taskId, int $targetProjectId, int $sectionId, int $authorId): array|string
    {
        return $this->connection->transactional(function () use ($projectId, $taskId, $targetProjectId, $sectionId, $authorId): array|string {
            $task = $this->lockTask($projectId, $taskId);
            if (null === $task) {
                return 'task_not_found';
            }
            return $this->addPlacement($task, $targetProjectId, $sectionId, $authorId, $projectId);
        });
    }

    /** The caller holds the task lock. Existing placements require access to the selected source board. */
    public function addPlacement(array $task, int $projectId, int $sectionId, int $authorId, ?int $sourceProjectId = null): array|string
    {
        $taskId = (int) $task['id'];
        $projects = null === $sourceProjectId ? [$projectId] : [$projectId, $sourceProjectId];
        sort($projects, SORT_NUMERIC);
        foreach ($projects as $id) {
            if (!$this->lockBoard($id)) {
                return $id === $projectId ? 'section_not_found' : 'task_not_found';
            }
        }
        $allowed = $this->connection->fetchOne(TaskVisibility::PROJECTS.<<<'SQL'
            SELECT id FROM visible_projects WHERE id = :project_id AND archived_at IS NULL
            SQL, ['project_id' => $projectId, 'owner_id' => $authorId, 'member_id' => $authorId]);
        if (false === $allowed || !$this->sectionExists($projectId, $sectionId)) {
            return 'section_not_found';
        }
        if (null !== $this->findTask($projectId, $taskId)) {
            return 'placement_exists';
        }

        // Access to the source can change while the target board is locked by another writer.
        $sourceCheck = null === $sourceProjectId ? '' : <<<'SQL'
            WHERE EXISTS (
                SELECT 1 FROM visible_placements source
                WHERE source.task_id = editable_task.id AND source.project_id = :source_project_id
                    AND source.project_archived_at IS NULL
            )
            SQL;
        $select = 'SELECT target.id, editable_task.id, :section_id, ('.self::NEXT_POSITION.')'.<<<SQL

            FROM editable_task
            JOIN visible_projects target ON target.id = :project_id
            $sourceCheck
            SQL;
        $insert = Sql::insertSelect($this->connection,
            'INSERT INTO task_placement (project_id, task_id, section_id, position)',
            TaskVisibility::editable($this->connection),
            $select,
        );
        $inserted = $this->connection->executeStatement($insert, TaskVisibility::parameters($taskId, $authorId) + [
            'project_id' => $projectId,
            'section_id' => $sectionId,
        ] + (null === $sourceProjectId ? [] : ['source_project_id' => $sourceProjectId]));
        if (0 === $inserted) {
            return 'task_not_found';
        }

        $task['id'] = $taskId;
        $task['sectionId'] = $sectionId;
        $task['position'] = $this->placementPosition($projectId, $taskId);
        $this->history->record($taskId, $authorId, TaskHistoryOperation::PlacementAdded, $projectId, null, $this->placement($task));

        return $task;
    }

    /** @return array|'task_not_found'|'section_not_found'|'anchor_not_found' */
    public function moveTask(int $projectId, int $taskId, int $sectionId, ?int $beforeTaskId, int $authorId): array|string
    {
        return $this->connection->transactional(function () use ($projectId, $taskId, $sectionId, $beforeTaskId, $authorId): array|string {
            if (!$this->lockBoard($projectId)) {
                return 'task_not_found';
            }
            $task = $this->findTask($projectId, $taskId);
            if (null === $task) {
                return 'task_not_found';
            }
            if (!$this->sectionExists($projectId, $sectionId)) {
                return 'section_not_found';
            }

            $previousDestination = $this->orderedTaskIds($projectId, $sectionId);
            $destination = array_values(array_diff($previousDestination, [$taskId]));
            $position = null === $beforeTaskId ? count($destination) : array_search($beforeTaskId, $destination, true);
            if (false === $position) {
                return 'anchor_not_found';
            }
            array_splice($destination, $position, 0, [$taskId]);

            $sourceId = $task['sectionId'];
            $order = [$sectionId => $destination];
            $previousSource = $previousDestination;
            if ($sourceId !== $sectionId) {
                $previousSource = $this->orderedTaskIds($projectId, $sourceId);
                $order[$sourceId] = array_values(array_diff($previousSource, [$taskId]));
            }
            $positions = $this->writeOrder($projectId, $order);

            $updated = array_replace($task, ['sectionId' => $sectionId, 'position' => $positions[$taskId]]);
            // Rewriting a gapped column can change positions without changing the order.
            if ($destination !== $previousDestination) {
                $this->history->record(
                    $taskId, $authorId, TaskHistoryOperation::Moved, $projectId,
                    [...$this->placement($task), 'index' => array_search($taskId, $previousSource, true)],
                    [...$this->placement($updated), 'index' => $position],
                );
            }

            return $updated;
        });
    }

    /**
     * @return array{id: int}|'task_not_found'|'archive_required'|'task_action_unavailable'
     */
    public function removePlacement(int $projectId, int $taskId, int $authorId): array|string
    {
        return $this->connection->transactional(function () use ($projectId, $taskId, $authorId): array|string {
            if (null === $this->lockTask($projectId, $taskId)) {
                return 'task_not_found';
            }
            if (!$this->lockBoard($projectId)) {
                return 'task_not_found';
            }
            // A concurrent move can change the placement while the board lock is pending.
            $task = $this->findTask($projectId, $taskId);
            $access = TaskVisibility::placementAccess($this->connection, $taskId, $authorId);
            $action = TaskVisibility::removalAction($projectId, $access);
            if ('unplace' !== $action) {
                return $action;
            }
            $this->connection->delete('task_placement', ['project_id' => $projectId, 'task_id' => $taskId]);
            $this->history->record($taskId, $authorId, TaskHistoryOperation::PlacementRemoved, $projectId, $this->placement($task), null);

            return ['id' => $taskId];
        });
    }

    public function findTask(int $projectId, int $taskId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT task.id, task.name, task.description, task.completed, placement.section_id, placement.position
             FROM task_placement AS placement JOIN task ON task.id = placement.task_id
             WHERE placement.project_id = ? AND placement.task_id = ? AND task.archived_at IS NULL',
            [$projectId, $taskId],
        );

        return false === $row ? null : $this->taskData($row);
    }

    public function updateTask(int $projectId, int $taskId, ?string $name, ?string $description, int $authorId): ?array
    {
        return $this->connection->transactional(function () use ($projectId, $taskId, $name, $description, $authorId): ?array {
            $task = $this->lockTask($projectId, $taskId);
            if (null === $task || !$this->lockBoard($projectId)) {
                return null;
            }
            return $this->saveTask($task, $name, $description, $authorId);
        });
    }

    /** The caller holds the task lock. */
    public function saveTask(array $task, ?string $name, ?string $description, int $authorId): array
    {
        $taskId = (int) $task['id'];
        $updated = ['name' => $name ?? $task['name'], 'description' => $description ?? $task['description']];
        $changes = array_diff_assoc($updated, $task);
        if ([] !== $changes) {
            $this->connection->update('task', $changes, ['id' => $taskId]);
            $this->history->record(
                $taskId, $authorId, TaskHistoryOperation::Updated, null, array_intersect_key($task, $changes), $changes,
            );
        }

        return array_replace($task, $changes);
    }

    private function lockTask(int $projectId, int $taskId): ?array
    {
        if (false === $this->connection->fetchOne(
            'SELECT task.id FROM task JOIN task_placement AS placement ON placement.task_id = task.id
             WHERE placement.project_id = ? AND task.id = ? AND task.archived_at IS NULL'.Sql::writeLock($this->connection, 'task'),
            [$projectId, $taskId],
        )) {
            return null;
        }

        // Recheck the placement after waiting for concurrent writes to this task.
        return $this->findTask($projectId, $taskId);
    }

    private function lockBoard(int $projectId): bool
    {
        // Serialize placement writes on a board. Cross-board operations take an existing task lock first.
        return ProjectWriteLock::active($this->connection, $projectId, exclusive: true);
    }

    private function sectionExists(int $projectId, int $sectionId): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT id FROM board_section WHERE project_id = ? AND id = ?',
            [$projectId, $sectionId],
        );
    }

    /** @return list<int> */
    private function orderedTaskIds(int $projectId, int $sectionId): array
    {
        return array_map(intval(...), $this->connection->fetchFirstColumn(
            'SELECT placement.task_id FROM task_placement placement JOIN task ON task.id = placement.task_id
             WHERE placement.project_id = ? AND placement.section_id = ? AND task.archived_at IS NULL ORDER BY placement.position',
            [$projectId, $sectionId],
        ));
    }

    /** @param array<int, list<int>> $order
     * @return array<int, int> Positions of the reordered active tasks
     */
    private function writeOrder(int $projectId, array $order): array
    {
        $reserved = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT placement.section_id, placement.position FROM task_placement placement JOIN task ON task.id = placement.task_id
             WHERE placement.project_id = ? AND placement.section_id IN (?) AND task.archived_at IS NOT NULL',
            [$projectId, array_keys($order)], [ParameterType::INTEGER, ArrayParameterType::INTEGER],
        ) as $slot) {
            $reserved[$slot['section_id']][$slot['position']] = true;
        }
        $changes = [];
        $positions = [];
        foreach ($order as $sectionId => $taskIds) {
            $position = 0;
            foreach ($taskIds as $taskId) {
                while (isset($reserved[$sectionId][$position])) {
                    ++$position;
                }
                $changes[] = ['task_id' => $taskId, 'section_id' => $sectionId, 'position' => $position];
                $positions[$taskId] = $position++;
            }
        }
        $changesJson = json_encode($changes, JSON_THROW_ON_ERROR);
        if (Sql::isMysql($this->connection)) {
            $this->writeMysqlOrder($projectId, $changesJson, max($positions));

            return $positions;
        }

        // PostgreSQL checks the final positions after this single statement.
        $this->connection->executeStatement(
            'UPDATE task_placement AS placement
             SET section_id = new_order.section_id, position = new_order.position
             FROM json_to_recordset(CAST(? AS json)) AS new_order(task_id int, section_id int, position int)
             WHERE placement.project_id = ? AND placement.task_id = new_order.task_id
               AND (placement.section_id, placement.position) IS DISTINCT FROM (new_order.section_id, new_order.position)',
            [$changesJson, $projectId],
        );

        return $positions;
    }

    private function writeMysqlOrder(int $projectId, string $changes, int $lastFinalPosition): void
    {
        $lastPosition = (int) $this->connection->fetchOne(
            'SELECT MAX(position) FROM task_placement WHERE project_id = ?', [$projectId],
        );
        $stagingStart = max($lastPosition, $lastFinalPosition) + 1;
        $update = <<<'SQL'
            UPDATE task_placement placement
            JOIN JSON_TABLE(?, '$[*]' COLUMNS (
                ordinal FOR ORDINALITY,
                task_id INT PATH '$.task_id',
                section_id INT PATH '$.section_id',
                position BIGINT PATH '$.position'
            )) new_order ON placement.task_id = new_order.task_id
            SQL;

        // InnoDB checks uniqueness row by row. Move changed rows above all occupied and final slots
        // before writing the final positions. Both writes are covered by the same board lock and transaction.
        $this->connection->executeStatement($update.<<<'SQL'

            SET placement.position = ? + new_order.ordinal
            WHERE placement.project_id = ?
              AND (placement.section_id <> new_order.section_id OR placement.position <> new_order.position)
            SQL, [$changes, $stagingStart, $projectId]);
        $this->connection->executeStatement($update.<<<'SQL'

            SET placement.section_id = new_order.section_id, placement.position = new_order.position
            WHERE placement.project_id = ? AND placement.position >= ?
            SQL, [$changes, $projectId, $stagingStart]);
    }

    private function appendTask(int $projectId, int $sectionId, int $taskId): int
    {
        $this->connection->executeStatement(
            'INSERT INTO task_placement (project_id, task_id, section_id, position)
             SELECT :project_id, :task_id, :section_id, ('.self::NEXT_POSITION.')',
            ['project_id' => $projectId, 'task_id' => $taskId, 'section_id' => $sectionId],
        );

        return $this->placementPosition($projectId, $taskId);
    }

    private function placementPosition(int $projectId, int $taskId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT position FROM task_placement WHERE project_id = ? AND task_id = ?', [$projectId, $taskId],
        );
    }

    private function placement(array $task): array
    {
        return ['sectionId' => $task['sectionId'], 'position' => $task['position']];
    }

    private function taskData(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'description' => $row['description'],
            'sectionId' => (int) $row['section_id'],
            'position' => (int) $row['position'],
        ] + (!empty($row['completed']) ? ['completed' => true] : []);
    }
}
